<?php

namespace Hudhaifas\AI\Extension;

use Hudhaifas\AI\Model\AIUsageLog;
use Hudhaifas\AI\Service\VectorStoreService;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\ArrayList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Security;

/**
 * ContentExtension
 *
 * Abstract DataExtension that adds AI content generation and vector search
 * capabilities to any DataObject.
 *
 * Architecture:
 *   - Extension is a thin "Sensor/Trigger" layer only
 *   - All RAG logic (embedding, indexing, searching) lives in VectorStoreService
 *   - Extension triggers the service; service owns the execution and accounting
 *
 * Two indexing use cases:
 *   1. Lifecycle (onAfterWrite/onAfterDelete): calls service with null member → no logging
 *   2. User-initiated (via controller): calls service with member → AIUsageLog recorded
 *
 * Usage:
 *   class EtymologyWordContentExtension extends ContentExtension {
 *       public function getStaticInstructions(): string { ... }
 *       public function getDynamicContext(): string { ... }
 *       public function getContentField(): string { return 'Description'; }
 *       public function saveContent(string $content): void { ... }
 *       public function getVectorStoreName(): string { return 'etymology'; }
 *   }
 */
abstract class ContentExtension extends Extension {
    private static $db = [
        'IsAIGenerated' => 'Boolean',
    ];
    private static $has_many = [
        'AIUsageLogs' => AIUsageLog::class . '.Entity',
    ];

    /**
     * Static system prompt for the LLM.
     *
     * Defines what kind of content to generate (tone, length, format).
     * Cached by Anthropic for cost savings. Keep stable across requests.
     */
    abstract public function getStaticInstructions(): string;

    /**
     * Dynamic entity context for the LLM.
     *
     * Returns the entity's data (typically JSON) that the LLM uses to generate content.
     * Called fresh on each request. Keep concise.
     */
    abstract public function getDynamicContext(): string;

    /**
     * Natural language text sent to the embedding model.
     * Override to provide search-optimised text different from getDynamicContext().
     * Falls back to getDynamicContext() if not overridden.
     */
    public function getSearchableText(): string {
        return $this->getDynamicContext();
    }

    /**
     * Persist the approved/edited content to the entity.
     *
     * Called by PersistContentNode after user approval.
     * Typically sets the content field and IsAIGenerated flag, then writes.
     */
    abstract public function saveContent(string $content): void;

    /**
     * The DB field name that stores the generated content.
     *
     * Used by the Content Widget template to display existing content.
     */
    abstract public function getContentField(): string;

    // =========================================================================
    // Vector Store Methods
    // =========================================================================

    /**
     * Whether vector store indexing is enabled for this class.
     * Override and return false to opt out.
     */
    public function vectorStoreEnabled(): bool {
        return true;
    }

    /**
     * The vector store name for this class.
     * Override to specify which store to index into.
     */
    abstract public function getVectorStoreName(): string;

    /**
     * Provides the indexable representation of this object.
     * Called by VectorStoreService::index() - the single source of truth
     * for what gets stored in the vector store.
     * Returns null if the object should be skipped (content too short, empty, etc.).
     *
     * @param int $maxChars Truncation limit to stay within embedding model token limits
     * @return array|null ['content', 'source_type', 'source_id', 'metadata'] or null
     */
    public function toIndexItem(int $maxChars = 8000): ?array {
        $content = $this->getSearchableText();

        if (strlen($content) < 20) {
            return null;
        }

        if (strlen($content) > $maxChars) {
            $content = mb_substr($content, 0, $maxChars);
        }

        return [
            'content' => $content,
            'source_type' => $this->owner->ClassName,
            'source_id' => $this->owner->ID,
            'metadata' => ['title' => $this->owner->getTitle()],
        ];
    }

    /**
     * Lifecycle trigger: index this object via the service with no member (no logging).
     * Called by onAfterWrite(). For user-initiated indexing use VectorStoreController.
     */
    public function indexSelf(): void {
        if (!$this->vectorStoreEnabled()) {
            return;
        }
        $this->getVectorStoreService()->index([$this->owner], null);
    }

    /**
     * Remove this object from its vector store via the service.
     */
    protected function removeFromIndex(): void {
        if (!$this->vectorStoreEnabled()) {
            return;
        }
        $this->getVectorStoreService()->removeFromIndex($this->owner);
    }

    /**
     * Auto-index when relevant fields change.
     */
    public function onAfterWrite(): void {
        if ($this->owner->isChanged('Content') || $this->owner->isChanged('Title')) {
            $this->indexSelf();
        }
    }

    /**
     * Automatically remove from vector store when the DataObject is deleted.
     */
    public function onAfterDelete(): void {
        $this->removeFromIndex();
    }

    /**
     * Find similar DataObjects based on this object's content.
     * Logging only happens when a member is present.
     *
     * @return ArrayList
     */
    /**
     * Find similar DataObjects based on this object's content.
     * Logging only happens when a member is present.
     *
     * @param float|null $threshold When set, only returns results scoring above this value.
     *                              Use 0.95+ for duplicate detection, null for related items.
     *                              Each returned object has SimilarityScore injected (0.0-1.0).
     * @return ArrayList
     */
    public function getSimilarItems(?float $threshold = null): ArrayList {
        $member = Security::getCurrentUser();
        $results = $this->getVectorStoreService()->findSimilar($this->owner, $member)->results;

        $list = ArrayList::create();
        foreach ($results as $result) {
            if ($threshold !== null && $result['score'] < $threshold) {
                continue;
            }
            $object = DataObject::get($result['source_type'])->byID((int)$result['source_id']);
            if ($object && $object->exists()) {
                $object->SimilarityScore = round($result['score'], 3);
                $list->push($object);
            }
        }
        return $list;
    }

    /**
     * Find possible duplicate DataObjects based on semantic similarity.
     * Only returns records scoring above the threshold - high scores indicate
     * the same real-world entity was likely entered more than once.
     *
     * Useful in onBeforeWrite() or CMS validators to warn editors before saving.
     * Each returned object has a SimilarityScore property injected (0.0 - 1.0).
     *
     * @param float $threshold Minimum similarity score (default 0.95 = very likely duplicate)
     * @return ArrayList
     */
    /**
     * Find possible duplicate DataObjects (score >= threshold).
     * Convenience wrapper around getSimilarItems() with a high default threshold.
     *
     * @param float $threshold Minimum similarity score (default 0.95)
     * @return ArrayList
     */
    public function getPossibleDuplicates(float $threshold = 0.95): ArrayList {
        return $this->getSimilarItems($threshold);
    }

    /**
     * Get the VectorStoreService instance.
     */
    protected function getVectorStoreService(): VectorStoreService {
        return Injector::inst()->get(VectorStoreService::class);
    }
}
