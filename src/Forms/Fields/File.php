<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;
use Override;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function ltrim;
use function max;
use function strtolower;
use function trim;

/** A file upload field, stored privately outside public/. */
final class File extends FormField
{
    /** Default allowed file extensions. */
    public const array DEFAULT_ACCEPT = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    /** @var list<string> lowercase extensions without leading dots */
    public readonly array $accept;

    /** Maximum file size in megabytes (capped by LapisConfig::$maxUploadMb). */
    public readonly int $maxMb;

    /**
     * A file upload field: its label, whether it is required, the allowed
     * extensions, the maximum size in MB, whether to attach it to notification
     * e-mails, and an optional help text.
     *
     * @param list<string> $accept
     * @param array<string, scalar|list<scalar>> $showWhen shown and validated only when the other fields match (see FormField)
     */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    public function __construct(
        string $label,
        bool $required = false,
        array $accept = self::DEFAULT_ACCEPT,
        int $maxMb = 5,
        public readonly bool $attach = true,
        ?string $help = null,
        array $showWhen = [],
    ) {
        parent::__construct('file', $label, $required, help: $help, showWhen: $showWhen);

        $normalized = array_values(array_unique(array_filter(
            array_map(static fn (string $ext): string => ltrim(strtolower(trim($ext)), characters: '.'), $accept),
            static fn (string $ext): bool => '' !== $ext,
        )));

        $this->accept = [] === $normalized ? self::DEFAULT_ACCEPT : $normalized;
        $this->maxMb = max(1, $maxMb);
    }

    /** File uploads arrive in $request->files and are validated by SubmissionFiles. */
    #[Override]
    public function validate(mixed $raw): array
    {
        return [null, null];
    }
}
