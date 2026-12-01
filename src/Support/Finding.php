<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

final readonly class Finding
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const INFO = 'info';

    /**
     * @param  list<string>  $files
     */
    public function __construct(
        public string $level,
        public string $code,
        public string $message,
        public ?string $stack = null,
        public ?string $file = null,
        public array $files = [],
    ) {}

    /**
     * @return array<string, string|list<string>>
     */
    public function toArray(): array
    {
        $data = ['level' => $this->level, 'code' => $this->code, 'message' => $this->message];

        if ($this->stack !== null) {
            $data['stack'] = $this->stack;
        }
        if ($this->file !== null) {
            $data['file'] = $this->file;
        }
        if ($this->files !== []) {
            $data['files'] = $this->files;
        }

        return $data;
    }
}
