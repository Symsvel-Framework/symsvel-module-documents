<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Recovery;

/** @internal Machine-readable statuses; never infer verified absence from NOT_VISIBLE. */
enum RecoveryStatus: string
{
    case VERIFIED = 'verified';
    case MISMATCH = 'mismatch';
    case PRESENT = 'present';
    case NOT_VISIBLE = 'not_visible';
    case NOT_FOUND = 'not_found';
}
