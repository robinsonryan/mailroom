<?php

declare(strict_types=1);

namespace RobinsonRyan\Mailroom\Data;

/**
 * A file to attach to an OutgoingMessage: its name as the recipient sees it,
 * its MIME type and its bytes.
 */
final readonly class OutgoingAttachment
{
    public function __construct(
        public string $filename,
        public string $mime,
        public string $bytes,
    ) {}
}
