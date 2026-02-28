<?php

namespace Hudhaifas\AI\RAG;

use Hudhaifas\AI\Model\AIEmbeddingModel;
use NeuronAI\RAG\Document;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\Embeddings\OpenAIEmbeddingsProvider;
use NeuronAI\RAG\RAG;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;

/**
 * DataObjectRAG
 *
 * Extends NeuronAI's RAG class with SilverStripe-specific concerns:
 * - Vector store resolved via Injector (VectorStoreInterface binding in services.yml)
 * - Embeddings provider resolved from AIEmbeddingModel DB record
 * - Wraps provider with LoggedEmbeddingsProvider for usage tracking
 * - Filters search results by canView() permission
 *
 * The vector store backend is fully configurable via YAML - no code changes needed.
 * Default: SilverStripeCacheVectorStore (FileVectorStore-backed).
 * Override in your app YAML to use OpenSearch, Pinecone, Redis, etc.:
 *
 *   SilverStripe\Core\Injector\Injector:
 *     NeuronAI\RAG\VectorStore\VectorStoreInterface:
 *       class: MyApp\RAG\OpenSearchVectorStore
 *       type: prototype
 */
class DataObjectRAG extends RAG {
    use Injectable;

    protected string $storeName;

    public function __construct(string $storeName) {
        $this->storeName = $storeName;
        parent::__construct();
    }

    protected function getLogger(): LoggerInterface {
        return Injector::inst()->get(LoggerInterface::class);
    }

    // ── RAG overrides ─────────────────────────────────────────────────

    /**
     * Resolve the vector store via Injector.
     * Bound to SilverStripeCacheVectorStore by default (services.yml).
     * Override the VectorStoreInterface binding in YAML to swap backends.
     */
    protected function vectorStore(): VectorStoreInterface {
        return Injector::inst()->createWithArgs(VectorStoreInterface::class, [$this->storeName]);
    }

    /**
     * Resolve the embeddings provider from AIEmbeddingModel DB record.
     * Wraps with LoggedEmbeddingsProvider for usage tracking and verbose logging.
     * Called by RAG::resolveEmbeddingsProvider() on first use.
     */
    protected function embeddings(): EmbeddingsProviderInterface {
        $embeddingModel = AIEmbeddingModel::getDefault();
        $modelName = $embeddingModel?->Name ?? 'text-embedding-3-small';
        $dimensions = (int)($embeddingModel?->Dimensions ?? 1536);
        $provider = $embeddingModel?->Provider ?? 'OpenAI';

        switch ($provider) {
            case 'OpenAI':
                $apiKey = Environment::getEnv('OPENAI_API_KEY');
                if (!$apiKey) {
                    throw new \RuntimeException('OPENAI_API_KEY environment variable is not set');
                }
                $baseProvider = new OpenAIEmbeddingsProvider(
                    key: $apiKey,
                    model: $modelName,
                    dimensions: $dimensions
                );
                break;

            default:
                throw new \RuntimeException("Unsupported embedding provider: {$provider}");
        }

        return new LoggedEmbeddingsProvider($baseProvider, $modelName);
    }

    // ── SilverStripe-specific methods ─────────────────────────────────

    /**
     * Search for similar documents, filtered by canView().
     *
     * @return array[] Each item: ['content', 'source_type', 'source_id', 'score']
     */
    public function search(string $query): array {
        $store = $this->resolveVectorStore();
        if (method_exists($store, 'storeExists') && !$store->storeExists()) {
            $this->getLogger()->info('[DataObjectRAG] store not found, skipping', ['store' => $this->storeName]);
            return [];
        }

        $this->getLogger()->info('[DataObjectRAG] search', [
            'store' => $this->storeName,
            'query_len' => strlen($query),
            'query_preview' => mb_substr($query, 0, 80),
        ]);

        $embedding = $this->resolveEmbeddingsProvider()->embedText($query);

        $documents = $this->resolveVectorStore()->similaritySearch($embedding);

        $results = [];
        foreach ($documents as $doc) {
            $object = $this->resolveDocument($doc);
            if ($object && !$object->canView()) {
                continue;
            }
            $results[] = [
                'content' => $doc->getContent(),
                'source_type' => $doc->sourceType,
                'source_id' => $doc->sourceName,
                'score' => $doc->getScore(),
            ];
        }

        $this->getLogger()->info('[DataObjectRAG] search done', [
            'store' => $this->storeName,
            'count' => count($results),
            'results' => array_map(fn($r) => [
                'source_type' => $r['source_type'],
                'source_id' => $r['source_id'],
                'score' => round($r['score'], 4),
            ], $results),
        ]);
        return $results;
    }

    /**
     * Find documents similar to a DataObject, filtered by canView(), excluding self.
     *
     * @return array[]
     */
    public function findSimilar(DataObject $object, ?string $content = null): array {
        $content = $content ?: static::getEntityContent($object);
        if (empty($content)) {
            return [];
        }

        // Truncate to avoid exceeding embedding model token limit (~8000 tokens)
        if (strlen($content) > 8000) {
            $content = mb_substr($content, 0, 8000);
        }

        $results = $this->search($content);

        return array_values(array_filter(
            $results,
            fn($r) => $r['source_id'] !== (string)$object->ID
        ));
    }

    /**
     * Index documents - delegates to RAG::addDocuments() which handles
     * embed + store. Adds usage logging after.
     *
     * @param Document[] $documents
     */
    public function indexDocuments(array $documents, int $chunkSize = 50): int {
        $this->getLogger()->info('[DataObjectRAG] indexDocuments', ['store' => $this->storeName, 'count' => count($documents)]);
        $this->addDocuments($documents, $chunkSize);
        $this->getLogger()->info('[DataObjectRAG] indexDocuments done', ['store' => $this->storeName, 'count' => count($documents)]);
        return count($documents);
    }

    /**
     * Create a Document ready for indexing.
     */
    public static function createDocument(string $content, string $sourceType, int|string $sourceId, array $metadata = []): Document {
        $document = new Document($content);
        $document->sourceType = $sourceType;
        $document->sourceName = (string)$sourceId;
        foreach ($metadata as $key => $value) {
            $document->addMetadata($key, $value);
        }
        return $document;
    }

    /**
     * Delete documents by source.
     */
    public function deleteBySource(string $sourceType, string $sourceName): void {
        $this->resolveVectorStore()->deleteBySource($sourceType, $sourceName);
    }

    /**
     * Clear all documents from this store.
     * Delegates to the configured VectorStoreInterface backend.
     */
    public function clearStore(): void {
        $store = $this->resolveVectorStore();
        if (method_exists($store, 'clear')) {
            $store->clear();
        }
    }

    /**
     * Get token count from the last embedding operation on this RAG instance.
     */
    public function getLastTokens(string $type = 'search'): int {
        $provider = $this->resolveEmbeddingsProvider();
        if (!$provider instanceof LoggedEmbeddingsProvider) {
            return 0;
        }
        return $type === 'index'
            ? $provider->getLastBatchTotalTokens()
            : $provider->getLastTotalTokens();
    }

    /**
     * Get indexable content from a DataObject.
     */
    public static function getEntityContent(DataObject $entity): string {
        if ($entity->hasMethod('getSearchableText')) {
            return $entity->getSearchableText();
        }
        if ($entity->hasMethod('getDynamicContext')) {
            return $entity->getDynamicContext();
        }
        $parts = [];
        if ($entity->hasField('Title')) $parts[] = $entity->Title;
        if ($entity->hasField('Content')) $parts[] = strip_tags($entity->Content);
        return implode("\n", $parts);
    }

    /**
     * Resolve a Document back to its source DataObject.
     */
    public function resolveDocument(Document $document): ?DataObject {
        $sourceType = $document->sourceType;
        $sourceId = $document->sourceName;

        if (empty($sourceType) || empty($sourceId)) {
            return null;
        }
        if (!class_exists($sourceType) && !ClassInfo::exists($sourceType)) {
            return null;
        }
        return DataObject::get($sourceType)->byID((int)$sourceId);
    }
}
