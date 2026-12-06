<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

enum DocumentVisibility: string
{
    case PUBLIC = 'public';
    case PRIVATE = 'private';
}
