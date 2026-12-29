<?php

namespace App\Sso;

/** auth.controleonline.com did not answer (network, 5xx, 429): the sync is retried later. */
final class CentralSsoUnavailable extends \RuntimeException
{
}
