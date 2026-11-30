<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer;

enum Encryption
{
    case StartTls;
    case ImplicitTls;
    /** Explicit opt-in, unauthenticated only. */
    case None;
}
