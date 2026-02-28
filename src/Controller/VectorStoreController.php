<?php

namespace Hudhaifas\AI\Controller;

use Hudhaifas\AI\Service\VectorStoreService;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * VectorStoreController provides REST endpoints for vector search.
 *
 * Routes:
 *   POST /api/ai/vector/search  - semantic search in a named store
 *   POST /api/ai/vector/similar - find similar items to a DataObject
 */
class VectorStoreController extends BaseAPIController {
    private static string $url_segment = 'api/ai/vector';
    private static array $allowed_actions = [
        'search',
        'similar',
        'store',
    ];
    private static array $url_handlers = [
        'POST search' => 'search',
        'POST similar' => 'similar',
        'POST store' => 'store',
    ];
    protected VectorStoreService $service;

    protected function init(): void {
        parent::init();
        $this->service = Injector::inst()->get(VectorStoreService::class);
    }

    /**
     * POST /api/ai/vector/search
     *
     * Body: { "entity_class": "EtymologyWord", "query": "..." }
     * Store is derived from entity_class via getVectorStoreName().
     */
    public function search(HTTPRequest $request): HTTPResponse {
        try {
            $member = $this->requireMember();
            $body = $this->parseBody($request);

            $query = trim($body['query'] ?? '');
            $entityClass = trim($body['entity_class'] ?? '');

            if (!$query) return $this->jsonError('Missing required field: query', 400);
            if (!$entityClass) return $this->jsonError('Missing required field: entity_class', 400);

            $entity = $this->resolveEntity($entityClass, 0, $member);
            $store = $entity->getVectorStoreName();
            $response = $this->service->search($query, $store, $member, $entity);

            return $this->json(array_merge(['query' => $query], $response->toArray()));

        } catch (HTTPResponse_Exception $e) {
            return $this->jsonError($e->getResponse()->getBody(), $e->getResponse()->getStatusCode());
        } catch (Throwable $e) {
            $this->logger->error('[VectorStoreController] search error', ['error' => $e->getMessage()]);
            return $this->jsonError('Search failed: ' . $e->getMessage());
        }
    }

    /**
     * POST /api/ai/vector/similar
     *
     * Body: { "entity_class": "Male", "entity_id": 123, "content": "..." (optional) }
     * Store is derived from entity_class via getVectorStoreName().
     */
    public function similar(HTTPRequest $request): HTTPResponse {
        try {
            $member = $this->requireMember();
            $body = $this->parseBody($request);

            $entityClass = trim($body['entity_class'] ?? '');
            $entityId = (int)($body['entity_id'] ?? 0);
            $content = trim($body['content'] ?? '') ?: null;

            if (!$entityClass) return $this->jsonError('Missing required field: entity_class', 400);
            if (!$entityId) return $this->jsonError('Missing required field: entity_id', 400);

            $object = $this->resolveEntity($entityClass, $entityId, $member);
            $response = $this->service->findSimilar($object, $member, $content);

            return $this->json(array_merge(['source' => ['entity_class' => $entityClass, 'entity_id' => $entityId]], $response->toArray()));

        } catch (HTTPResponse_Exception $e) {
            return $this->jsonError($e->getResponse()->getBody(), $e->getResponse()->getStatusCode());
        } catch (Throwable $e) {
            $this->logger->error('[VectorStoreController] similar error', ['error' => $e->getMessage()]);
            return $this->jsonError('Similar search failed: ' . $e->getMessage());
        }
    }

    /**
     * POST /api/ai/vector/store
     *
     * Body: { "entity_class": "EtymologyWord", "entity_ids": [1, 2, 3] }
     * Store is derived from entity_class via getVectorStoreName().
     * The service is responsible for calling toIndexItem() on each object.
     */
    public function store(HTTPRequest $request): HTTPResponse {
        try {
            $member = $this->requireMember();
            $body = $this->parseBody($request);

            $entityClass = trim($body['entity_class'] ?? '');
            $entityIds = $body['entity_ids'] ?? [];

            if (!$entityClass) return $this->jsonError('Missing required field: entity_class', 400);
            if (empty($entityIds) || !is_array($entityIds)) return $this->jsonError('Missing required field: entity_ids', 400);

            $objects = [];
            foreach ($entityIds as $id) {
                $objects[] = $this->resolveEntity($entityClass, (int)$id, $member, 'edit');
            }

            $result = $this->service->index($objects, $member);

            return $this->json($result);

        } catch (HTTPResponse_Exception $e) {
            return $this->jsonError($e->getResponse()->getBody(), $e->getResponse()->getStatusCode());
        } catch (Throwable $e) {
            $this->logger->error('[VectorStoreController] store error', ['error' => $e->getMessage()]);
            return $this->jsonError('Indexing failed: ' . $e->getMessage());
        }
    }

    /**
     * Parse request body from either JSON or form-encoded POST.
     */
    protected function parseBody(HTTPRequest $request): array {
        $contentType = $request->getHeader('Content-Type') ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            return $this->parseJsonBody($request);
        }
        // Fall back to POST vars
        return $request->postVars() ?: [];
    }
}
