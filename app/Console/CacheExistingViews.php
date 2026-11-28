<?php

namespace App\Console;

use Illuminate\Foundation\Console\ViewCacheCommand;

final class CacheExistingViews extends ViewCacheCommand
{
    protected function paths()
    {
        // Module providers can register optional override paths before those directories exist.
        return parent::paths()->filter(static fn (string $path): bool => is_dir($path));
    }
}
