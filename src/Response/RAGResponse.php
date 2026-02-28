<?php

namespace Hudhaifas\AI\Response;

/**
 * RAGResponse
 *
 * Typed response from VectorStoreService search/findSimilar operations.
 * Mirrors AgentResponse/ContentResponse pattern.
 * Usage stats are included in toArray() so the UI can display token costs.
 */
class RAGResponse {
    /**
     * @var array[] Search results with content, source_type, source_id, score
     */
    public readonly array $results;
    /**
     * @var int Number of results returned
     */
    public readonly int $count;
    /**
     * @var string The vector store name that was searched
     */
    public readonly string $store;
    /**
     * @var array Token usage statistics from the embedding API call
     */
    public readonly array $usage;

    public function __construct(array $results, int $count, string $store, array $usage = []) {
        $this->results = $results;
        $this->count = $count;
        $this->store = $store;
        $this->usage = $usage;
    }

    public static function fromResults(array $results, string $store, array $usage = []): self {
        return new self(
            results: $results,
            count: count($results),
            store: $store,
            usage: $usage,
        );
    }

    public function toArray(): array {
        return [
            'results' => $this->results,
            'count' => $this->count,
            'store' => $this->store,
            'usage' => $this->usage,
        ];
    }
}
