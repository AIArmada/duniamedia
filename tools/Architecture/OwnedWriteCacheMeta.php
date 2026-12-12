<?php

declare(strict_types=1);

namespace AppArchitecture\StaticAnalysis;

use App\Platform\FeatureCatalog;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use RuntimeException;

final readonly class OwnedWriteCacheMeta implements ResultCacheMetaExtension
{
    public function __construct(private string $projectRoot) {}

    public function getKey(): string
    {
        return 'duniamedia.owned-write';
    }

    public function getHash(): string
    {
        $state = [FeatureCatalog::scan($this->projectRoot)];
        foreach ([__FILE__, __DIR__.'/OwnedWriteRule.php', __DIR__.'/../../app/Platform/FeatureCatalog.php'] as $file) {
            $hash = hash_file('sha256', $file);

            if ($hash === false) {
                throw new RuntimeException("Cannot hash policy input: {$file}");
            }

            $state[] = $hash;
        }

        return hash('sha256', serialize($state));
    }
}
