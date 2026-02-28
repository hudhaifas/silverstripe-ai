<?php

namespace Hudhaifas\AI\Extension;

use Hudhaifas\AI\Model\AIChatModel;
use Hudhaifas\AI\Model\AIEmbeddingModel;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataExtension;

/**
 * SiteConfigAIExtension
 *
 * Extends SiteConfig to store default AI model configuration.
 * Used by MemberAIExtension::getModelAndCalculateCost() to resolve
 * the free and paid tier models.
 */
class SiteConfigAIExtension extends DataExtension {
    private static $has_one = [
        'DefaultFreeAIModel' => AIChatModel::class,
        'DefaultPaidAIModel' => AIChatModel::class,
        'DefaultEmbeddingModel' => AIEmbeddingModel::class,
    ];

    public function updateCMSFields(FieldList $fields): void {
        $fields->addFieldsToTab('Root.AI', [
            DropdownField::create(
                'DefaultFreeAIModelID',
                'Default Free Tier Model',
                AIChatModel::get()->filter(['Active' => true, 'AllowedForFreeCredits' => true])->map('ID', 'Title')
            )->setDescription('Model used when member has only free credits')->setEmptyString('-- Select Model --'),

            DropdownField::create(
                'DefaultPaidAIModelID',
                'Default Paid Tier Model',
                AIChatModel::get()->filter(['Active' => true])->map('ID', 'Title')
            )->setDescription('Model used when member has purchased credits')->setEmptyString('-- Select Model --'),

            DropdownField::create(
                'DefaultEmbeddingModelID',
                'Default Embedding Model',
                AIEmbeddingModel::get()->filter(['Active' => true])->map('ID', 'Title')
            )->setDescription('Model used for vector indexing')->setEmptyString('-- Select Model --'),
        ]);
    }
}
