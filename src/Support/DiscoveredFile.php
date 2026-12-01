<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

final readonly class DiscoveredFile
{
    public const MATCHED_BY_PATTERN = 'pattern';

    public const MATCHED_BY_FOLDER = 'folder';

    public const MATCHED_BY_BOTH = 'both';

    public function __construct(
        public string $path,
        public string $relative,
        public string $basePath,
        public string $matchedBy,
    ) {}
}
