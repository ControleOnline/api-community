<?php

namespace App\Sso;

/** auth.controleonline.com refused the call (401/403/422): retrying does not help; fix the key or the data. */
final class CentralSsoRejected extends \RuntimeException
{
}
