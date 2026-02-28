<?php

namespace Hudhaifas\AI\Service;

use Hudhaifas\AI\Model\AIEmbeddingModel;
use Hudhaifas\AI\Model\AIUsageLog;
use Hudhaifas\AI\RAG\DataObjectRAG;
use Hudhaifas\AI\Response\RAGResponse;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use Throwable;

/**
 * VectorStoreService orchestrates RAG search and indexing operations.
 *
 * Mirrors AgentService/ContentService pattern:
 * - Credit check via member->getModelAndCalculateCost()
 * - Delegates to DataObjectRAG for the actual RAG operation
 * - Logs usage to AIUsageLog
 * - Returns typed RAGResponse
 */
class VectorStoreService {
    use Injectable;

    protected LoggerInterface $logger;

    public function __construct() {
        $this->logger = Injector::inst()->get(LoggerInterface::class);
    }

    /**
     * Index DataObjects into their vector store.
     * Member is optional - null means lifecycle context (no logging).
     * Owns all RAG logic: calls toIndexItem(), creates Document, indexes, logs.
     *
     * @param DataObject[] $objects
     */
    public function index(array $objects, ?Member $member = null): array {
        if (empty($objects)) {
            return ['store' => '', 'indexed' => 0];
        }

        $model = AIEmbeddingModel::getDefault();
        $storeName = $objects[0]->getVectorStoreName();
        $totalTokens = 0;
        $indexed = 0;

        $this->logger->info('[VectorStoreService] index', [
            'store' => $storeName,
            'member_id' => $member?->ID,
            'count' => count($objects),
        ]);

        foreach ($objects as $object) {
            $item = $object->toIndexItem();
            if (!$item) continue;

            $document = DataObjectRAG::createDocument(
                $item['content'],
                $item['source_type'],
                $item['source_id'],
                $item['metadata'] ?? []
            );

            $rag = new DataObjectRAG($object->getVectorStoreName());
            $rag->indexDocuments([$document]);
            $tokens = $rag->getLastTokens('index');

            if ($member && $tokens > 0 && $model) {
                AIUsageLog::record($member, $model, $object, null, true, null, 'index', $tokens);
            }

            $totalTokens += $tokens;
            $indexed++;
        }

        $this->logger->info('[VectorStoreService] index done', [
            'store' => $storeName,
            'indexed' => $indexed,
            'tokens' => $totalTokens,
        ]);

        return ['store' => $storeName, 'indexed' => $indexed];
    }

    /**
     * Semantic search in a named store.
     *
     * @throws HTTPResponse_Exception
     */
    public function search(string $query, string $storeName, ?Member $member = null, DataObject $contextEntity = null): RAGResponse {
        $model = AIEmbeddingModel::getDefault();
        if (!$model) {
            throw new HTTPResponse_Exception('No embedding model configured', 500);
        }

        $this->logger->info('[VectorStoreService] search', [
            'store' => $storeName,
            'member_id' => $member?->ID,
            'model' => $model->Name,
            'query_len' => strlen($query),
            'entity_class' => $contextEntity?->ClassName,
            'entity_id' => $contextEntity?->ID,
        ]);

        try {
            $startTime = microtime(true);
            $rag = new DataObjectRAG($storeName);
            $results = $rag->search($query);
            $duration = round((microtime(true) - $startTime) * 1000);

            $tokens = $rag->getLastTokens('search');
            $usage = AIUsageLog::record($member, $model, $contextEntity ?? DataObject::create(), null, true, null, 'search', $tokens);

            $this->logger->info('[VectorStoreService] search done', [
                'store' => $storeName,
                'count' => count($results),
                'duration_ms' => $duration,
                'tokens' => $tokens,
            ]);

            return RAGResponse::fromResults($results, $storeName, $usage);

        } catch (Throwable $e) {
            $this->logger->error('[VectorStoreService] search error', ['error' => $e->getMessage()]);
            throw new HTTPResponse_Exception('Search failed. Please try again.', 500);
        }
    }

    /**
     * Find documents similar to a DataObject.
     * Store is derived from the object - no need to pass it explicitly.
     * Member is optional - null means no logging (e.g. rendering related items in UI).
     *
     * @throws HTTPResponse_Exception
     */
    public function findSimilar(DataObject $object, ?Member $member = null, ?string $content = null): RAGResponse {
        $model = AIEmbeddingModel::getDefault();
        if (!$model) {
            throw new HTTPResponse_Exception('No embedding model configured', 500);
        }

        $storeName = $object->getVectorStoreName();

        $this->logger->info('[VectorStoreService] findSimilar', [
            'store' => $storeName,
            'member_id' => $member?->ID,
            'model' => $model->Name,
            'source_id' => $object->ID,
            'source_type' => $object->ClassName,
        ]);

        try {
            $startTime = microtime(true);
            $rag = new DataObjectRAG($storeName);
            $results = $rag->findSimilar($object, $content);
            $duration = round((microtime(true) - $startTime) * 1000);

            $tokens = $rag->getLastTokens('search');
            $usage = AIUsageLog::record($member, $model, $object, null, true, null, 'similar', $tokens);

            $this->logger->info('[VectorStoreService] findSimilar done', [
                'store' => $storeName,
                'count' => count($results),
                'duration_ms' => $duration,
                'tokens' => $tokens,
            ]);

            return RAGResponse::fromResults($results, $storeName, $usage);

        } catch (Throwable $e) {
            $this->logger->error('[VectorStoreService] findSimilar error', ['error' => $e->getMessage()]);
            throw new HTTPResponse_Exception('Similar search failed. Please try again.', 500);
        }
    }

    /**
     * Remove a DataObject from its vector store.
     */
    public function removeFromIndex(DataObject $object): void {
        $storeName = $object->getVectorStoreName();
        $rag = new DataObjectRAG($storeName);
        $rag->deleteBySource($object->ClassName, (string)$object->ID);
    }

    /**
     * Clear all documents from a named store via DataObjectRAG.
     */
    public function clearStore(string $storeName): void {
        (new DataObjectRAG($storeName))->clearStore();
    }
}
