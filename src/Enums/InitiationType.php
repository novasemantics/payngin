<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Enums;

enum InitiationType: string
{
    case Redirect = 'redirect';
    case FormPost = 'form_post';
}
