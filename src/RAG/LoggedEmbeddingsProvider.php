<?php

namespace Hudhaifas\AI\RAG;

use NeuronAI\RAG\Document;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\Embeddings\OpenAIEmbeddingsProvider;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use SilverStripe\Core\Injector\Injector;

/**
 * Wrapper around an embeddings provider that adds logging and usage tracking.
 *
 * Captures actual token counts from the API response (same pattern as CachedAnthropic
 * captures usage from the chat API response) so VectorStoreService can log to AIUsageLog.
 */
class LoggedEmbeddingsProvider implements EmbeddingsProviderInterface {
    protected EmbeddingsProviderInterface $provider;
    protected LoggerInterface $logger;
    protected string $model;
    protected int $lastPromptTokens = 0;
    protected int $lastTotalTokens = 0;
    protected int $lastBatchTotalTokens = 0;

    public function __construct(EmbeddingsProviderInterface $provider, string $model) {
        $this->provider = $provider;
        $this->model = $model;
        $this->logger = Injector::inst()->get(LoggerInterface::class);
    }

    public function embedDocument(Document $document): Document {
        return $this->provider->embedDocument($document);
    }

    public function embedDocuments(array $documents): array {
        $count = count($documents);
        $totalChars = array_sum(array_map(fn(Document $d) => strlen($d->getContent()), $documents));

        $this->logger->debug('[Embeddings] embedDocuments', [
            'model' => $this->model,
            'documents' => $count,
            'total_chars' => $totalChars,
        ]);

        $start = microtime(true);

        if ($this->provider instanceof OpenAIEmbeddingsProvider) {
            $result = $this->callOpenAIBatchAndCaptureUsage($documents);
        } else {
            $result = $this->provider->embedDocuments($documents);
        }

        $ms = round((microtime(true) - $start) * 1000);

        $this->logger->debug('[Embeddings] embedDocuments done', [
            'model' => $this->model,
            'documents' => count($result),
            'total_tokens' => $this->lastBatchTotalTokens,
            'duration_ms' => $ms,
        ]);

        return $result;
    }

    public function getLastBatchTotalTokens(): int {
        return $this->lastBatchTotalTokens;
    }

    public function embedText(string $text): array {
        $this->logger->debug('[Embeddings] embedText', [
            'model' => $this->model,
            'chars' => strlen($text),
        ]);

        $start = microtime(true);

        // If the inner provider is OpenAI, call its HTTP client directly
        // to capture usage — same pattern as CachedAnthropic reads $result['usage']
        if ($this->provider instanceof OpenAIEmbeddingsProvider) {
            $result = $this->callOpenAIAndCaptureUsage($text);
        } else {
            $result = $this->provider->embedText($text);
        }

        $ms = round((microtime(true) - $start) * 1000);

        $this->logger->debug('[Embeddings] embedText done', [
            'model' => $this->model,
            'embedding_dims' => count($result),
            'prompt_tokens' => $this->lastPromptTokens,
            'duration_ms' => $ms,
        ]);

        return $result;
    }

    public function getLastPromptTokens(): int {
        return $this->lastPromptTokens;
    }

    public function getLastTotalTokens(): int {
        return $this->lastTotalTokens;
    }

    /**
     * Call OpenAI batch embeddings and capture usage totals.
     */
    protected function callOpenAIBatchAndCaptureUsage(array $documents): array {
        $reflection = new ReflectionProperty(OpenAIEmbeddingsProvider::class, 'client');
        $reflection->setAccessible(true);
        $client = $reflection->getValue($this->provider);

        $dimensionsProp = new ReflectionProperty(OpenAIEmbeddingsProvider::class, 'dimensions');
        $dimensionsProp->setAccessible(true);
        $dimensions = $dimensionsProp->getValue($this->provider);

        $this->lastBatchTotalTokens = 0;
        $chunks = array_chunk($documents, 100);

        foreach ($chunks as $chunk) {
            $response = $client->post('', [
                'json' => [
                    'model' => $this->model,
                    'input' => array_map(fn(Document $d) => $d->getContent(), $chunk),
                    'encoding_format' => 'float',
                    ...($dimensions ? ['dimensions' => $dimensions] : []),
                ]
            ])->getBody()->getContents();

            $data = json_decode($response, true);
            $this->lastBatchTotalTokens += $data['usage']['total_tokens'] ?? 0;

            foreach ($data['data'] as $index => $item) {
                $chunk[$index]->embedding = $item['embedding'];
            }
        }

        return array_merge(...$chunks);
    }

    /**
     * Call OpenAI embeddings API directly to capture usage from the response,
     * mirroring how CachedAnthropic extracts $result['usage'] from the chat response.
     */
    protected function callOpenAIAndCaptureUsage(string $text): array {
        // Access the protected client via reflection - same approach as reading
        // the raw response that OpenAIEmbeddingsProvider discards
        $reflection = new ReflectionProperty(OpenAIEmbeddingsProvider::class, 'client');
        $reflection->setAccessible(true);
        $client = $reflection->getValue($this->provider);

        $dimensionsProp = new ReflectionProperty(OpenAIEmbeddingsProvider::class, 'dimensions');
        $dimensionsProp->setAccessible(true);
        $dimensions = $dimensionsProp->getValue($this->provider);

        $response = $client->post('', [
            'json' => [
                'model' => $this->model,
                'input' => $text,
                'encoding_format' => 'float',
                ...($dimensions ? ['dimensions' => $dimensions] : []),
            ]
        ])->getBody()->getContents();

        $data = json_decode($response, true);

        $this->lastPromptTokens = $data['usage']['prompt_tokens'] ?? 0;
        $this->lastTotalTokens = $data['usage']['total_tokens'] ?? 0;

        return $data['data'][0]['embedding'];
    }
}
