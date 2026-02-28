<?php

namespace Hudhaifas\AI\Tool;

use Hudhaifas\AI\Service\VectorStoreService;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Security;

/**
 * SemanticSearchTool allows agents to perform semantic/vector search.
 *
 * Searches a named vector store using embeddings for meaning-based retrieval.
 * Use when exact keyword search fails or when the user asks vague questions.
 *
 * Member is resolved from the current session - agents always run in a
 * member context so usage is always logged to AIUsageLog.
 */
class SemanticSearchTool extends Tool {
    protected string $storeName;

    public function __construct(string $storeName) {
        $this->storeName = $storeName;

        parent::__construct(
            name: 'SemanticSearch_' . $storeName,
            description: "Search the {$storeName} store for similar content by meaning using AI embeddings. Use this when the user asks vague questions, wants to find similar items, or when exact keyword search returns no results. Returns up to 5 results ranked by semantic similarity.",
            properties: [
                new ToolProperty(
                    name: 'query',
                    type: PropertyType::STRING,
                    description: 'The search query - describe what you are looking for in natural language.',
                    required: true
                ),
            ]
        );
    }

    public function __invoke(string $query): string {
        $member = Security::getCurrentUser();
        if (!$member) {
            return json_encode(['error' => 'Authentication required'], JSON_UNESCAPED_UNICODE);
        }

        /** @var VectorStoreService $service */
        $service = Injector::inst()->get(VectorStoreService::class);
        $response = $service->search($query, $this->storeName, $member);

        if (empty($response->results)) {
            return json_encode(['results' => [], 'count' => 0, 'message' => 'No results found'], JSON_UNESCAPED_UNICODE);
        }

        return json_encode([
            'results' => $response->results,
            'count' => count($response->results),
        ], JSON_UNESCAPED_UNICODE);
    }
}
