<?php

namespace Hudhaifas\AI\Task;

use Hudhaifas\AI\Extension\ContentExtension;
use Hudhaifas\AI\Service\VectorStoreService;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;

/**
 * Generic task to index DataObjects with ContentExtension into vector stores.
 *
 * Usage:
 *   vendor/bin/sake dev/tasks/VectorIndexTask
 *   vendor/bin/sake dev/tasks/VectorIndexTask class=Male
 *   vendor/bin/sake dev/tasks/VectorIndexTask class=Male limit=100
 *   vendor/bin/sake dev/tasks/VectorIndexTask class=Male limit=1000 offset=500
 *   vendor/bin/sake dev/tasks/VectorIndexTask clear=1
 *   vendor/bin/sake dev/tasks/VectorIndexTask clear=1 store=genealogy
 */
class VectorIndexTask extends BuildTask {
    private static $segment = 'VectorIndexTask';
    protected $title = 'Vector Index Task';
    protected $description = 'Index DataObjects with ContentExtension into vector stores';

    public function run($request) {
        $clear = $request->getVar('clear');
        $className = $request->getVar('class');
        $limit = (int)$request->getVar('limit');
        $offset = (int)$request->getVar('offset');

        /** @var VectorStoreService $service */
        $service = Injector::inst()->get(VectorStoreService::class);

        if ($clear) {
            $this->clearStores($service, $request->getVar('store'));
            return;
        }

        // Get all classes with ContentExtension
        $classes = $this->getIndexableClasses();

        if ($className) {
            // Filter to specific class (match full name or short name)
            $classes = array_filter($classes, function ($c) use ($className) {
                if ($c === $className) {
                    return true;
                }
                // Match short class name (without namespace)
                $parts = explode('\\', $c);
                return end($parts) === $className;
            });

            if (empty($classes)) {
                $this->log("❌ Class '{$className}' not found or doesn't have ContentExtension");
                return;
            }
        }

        foreach ($classes as $class) {
            $this->indexClass($service, $class, $limit, $offset);
        }

        $this->log("\n✅ Indexing complete!");
    }

    protected function getIndexableClasses(): array {
        $classes = [];

        foreach (ClassInfo::subclassesFor('SilverStripe\ORM\DataObject') as $class) {
            if ($class === 'SilverStripe\ORM\DataObject') {
                continue;
            }

            $extensions = $class::config()->get('extensions') ?? [];
            foreach ($extensions as $ext) {
                if (is_subclass_of($ext, ContentExtension::class) || $ext === ContentExtension::class) {
                    $classes[] = $class;
                    break;
                }
            }
        }

        return $classes;
    }

    protected function indexClass(VectorStoreService $service, string $class, int $limit, int $offset): void {
        $this->log("\n📋 Indexing {$class}...");

        $query = $class::get();
        $total = $query->count();

        if ($offset > 0) {
            $query = $query->limit($limit ?: null, $offset);
            $this->log("  Found {$total} records (offset {$offset}, limit " . ($limit ?: 'all') . ")");
        } elseif ($limit > 0) {
            $query = $query->limit($limit);
            $this->log("  Found {$total} records (limiting to {$limit})");
        } else {
            $this->log("  Found {$total} records");
        }

        $batch = [];
        $indexed = 0;
        $skipped = 0;
        $batchSize = 50;

        foreach ($query as $object) {
            if (!$object->canView()) {
                continue;
            }

            if (!$object->hasMethod('toIndexItem') || !$object->hasMethod('getVectorStoreName')) {
                continue;
            }

            $batch[] = $object;

            if (count($batch) >= $batchSize) {
                try {
                    // Pass null member - task is a system operation, no billing
                    $result = $service->index($batch, null);
                    $indexed += $result['indexed'];
                    $this->log("    Indexed {$indexed} documents...");
                } catch (\Exception $e) {
                    $this->log("    ⚠ Batch failed: " . $e->getMessage());
                }
                $batch = [];
            }
        }

        // Index remaining
        if (!empty($batch)) {
            try {
                $result = $service->index($batch, null);
                $indexed += $result['indexed'];
            } catch (\Exception $e) {
                $this->log("    ⚠ Final batch failed: " . $e->getMessage());
            }
        }

        if ($indexed === 0) {
            $this->log("  ⚠ No documents indexed");
            return;
        }

        $this->log("  ✓ Indexed {$indexed} documents total");
    }

    protected function clearStores(VectorStoreService $service, ?string $storeName = null): void {
        $this->log("🗑️ Clearing vector stores...");

        if ($storeName) {
            $this->clearStore($service, $storeName);
        } else {
            // Clear all known stores
            $stores = $this->getKnownStores();
            foreach ($stores as $store) {
                $this->clearStore($service, $store);
            }
        }

        $this->log("✅ Vector stores cleared");
    }

    protected function clearStore(VectorStoreService $service, string $storeName): void {
        $service->clearStore($storeName);
        $this->log("  ✓ Cleared {$storeName} store");
    }

    protected function getKnownStores(): array {
        $stores = [];
        foreach ($this->getIndexableClasses() as $class) {
            $obj = $class::singleton();
            if ($obj->hasMethod('getVectorStoreName')) {
                $stores[] = $obj->getVectorStoreName();
            }
        }
        return array_unique($stores);
    }

    protected function log(string $message): void {
        echo $message . "\n";
    }
}
