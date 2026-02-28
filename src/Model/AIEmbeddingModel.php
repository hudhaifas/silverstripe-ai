<?php

namespace Hudhaifas\AI\Model;

use SilverStripe\Forms\NumericField;
use SilverStripe\ORM\DB;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * AIEmbeddingModel
 *
 * Represents an embedding model (e.g. text-embedding-3-small).
 * Extends AIModel so all cost fields, usage logging, and CMS management
 * are inherited with no duplication.
 *
 * Embedding models only use InputCostPer1M - OutputCostPer1M and cache
 * costs remain 0. calculateRequestCost() in AIModel handles this correctly
 * since it only adds non-zero buckets.
 *
 * Default model configured via SiteConfig → AI → Default Embedding Model.
 */
class AIEmbeddingModel extends AIModel {
    private static string $table_name = 'AIEmbeddingModel';
    private static array $db = [
        'Dimensions' => 'Int', // Output vector dimensions
    ];
    private static array $defaults = [
        'Dimensions' => 1536,
    ];
    private static array $summary_fields = [
        'DisplayName',
        'Name',
        'Provider',
        'Dimensions',
        'FormattedInputCost' => 'Cost / 1M tokens',
        'Active',
    ];
    private static string $default_sort = 'InputCostPer1M ASC';

    public function getTitle(): string {
        return sprintf('%s (%s, %dd)', $this->DisplayName, $this->Provider, $this->Dimensions);
    }

    public function getCMSFields() {
        $fields = parent::getCMSFields();

        $fields->addFieldToTab('Root.Main',
            NumericField::create('Dimensions', 'Vector Dimensions')
                ->setDescription('Number of dimensions in the output embedding vector')
        );

        // Remove chat-specific tabs not relevant to embedding models
        $fields->removeByName(['Capabilities', 'CreditPolicy']);

        $this->addUsageChartsTab($fields);

        return $fields;
    }

    /**
     * Get the default active embedding model.
     * Resolves from SiteConfig first, then falls back to cheapest active model.
     */
    public static function getDefault(): ?self {
        try {
            $siteConfig = SiteConfig::current_site_config();
            if ($siteConfig && $siteConfig->DefaultEmbeddingModelID) {
                $model = self::get()->byID($siteConfig->DefaultEmbeddingModelID);
                if ($model && $model->Active) {
                    return $model;
                }
            }
            return self::get()->filter('Active', true)->sort('InputCostPer1M ASC')->first();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Seed default records on dev/build.
     * Pricing: https://openai.com/api/pricing/
     */
    public function requireDefaultRecords(): void {
        parent::requireDefaultRecords();

        $models = [
            // name, displayName, inputCostPer1M, dimensions
            // Pricing: https://openai.com/api/pricing/
            ['text-embedding-3-small', 'OpenAI Embedding Small', 0.02, 1536],
            ['text-embedding-3-large', 'OpenAI Embedding Large', 0.13, 3072],
            ['text-embedding-ada-002', 'OpenAI Ada 002 (legacy)', 0.10, 1536],
        ];

        foreach ($models as [$name, $displayName, $inputCost, $dimensions]) {
            if (self::get()->filter('Name', $name)->exists()) {
                continue;
            }
            $model = self::create();
            $model->Name = $name;
            $model->DisplayName = $displayName;
            $model->Provider = 'OpenAI';
            $model->InputCostPer1M = $inputCost;
            $model->Dimensions = $dimensions;
            $model->write();
            DB::alteration_message("Created AI Embedding Model: $displayName", 'created');
        }
    }
}
