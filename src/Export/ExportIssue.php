<?php

declare(strict_types=1);

namespace PimAgent\PimcoreBundle\Export;

// One problem that keeps an object, or a whole profile, from being exported. The codes the
// agent knows are product_inactive, required_value_missing, no_image and other; a profile may
// answer its own, which the agent shows by their label.
final class ExportIssue
{
    public function __construct(
        public readonly string $code,
        public readonly bool $blocking,
        public readonly ?string $field = null,
        public readonly ?string $label = null,
    )
    {
    }

    /** @return array{code: string, blocking: bool, field: ?string, label: ?string} keyed as PimAgentExportIssue */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'blocking' => $this->blocking,
            'field' => $this->field,
            'label' => $this->label,
        ];
    }
}
