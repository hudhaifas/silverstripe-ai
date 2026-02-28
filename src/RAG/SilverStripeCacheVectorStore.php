<?php

namespace Hudhaifas\AI\RAG;

use NeuronAI\RAG\VectorStore\FileVectorStore;
use SilverStripe\Core\Config\Configurable;

/**
 * SilverStripeCacheVectorStore
 *
 * Extends FileVectorStore with SilverStripe-aware construction.
 * Handles BASE_PATH resolution and YAML-configurable path/topK.
 *
 * Bound as the default VectorStoreInterface in services.yml.
 * To use a different backend, implement VectorStoreInterface with
 * $storeName as the first constructor argument, then override the binding:
 *
 *   SilverStripe\Core\Injector\Injector:
 *     NeuronAI\RAG\VectorStore\VectorStoreInterface:
 *       class: MyApp\RAG\OpenSearchVectorStore
 *       type: prototype
 *
 * Configuration:
 *   Hudhaifas\AI\RAG\SilverStripeCacheVectorStore:
 *     path: 'silverstripe-cache/rag'
 *     top_k: 5
 */
class SilverStripeCacheVectorStore extends FileVectorStore {
    use Configurable;

    private static string $path = 'silverstripe-cache/rag';
    private static int $top_k = 5;

    public function __construct(string $storeName) {
        parent::__construct(
            directory: BASE_PATH . '/' . (self::config()->get('path') ?: 'silverstripe-cache/rag'),
            topK: (int)(self::config()->get('top_k') ?: 5),
            name: $storeName
        );
    }

    public function storeExists(): bool {
        return file_exists($this->getFilePath());
    }
}
