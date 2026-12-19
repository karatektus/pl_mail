<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/** The provider's token endpoint failed on its side (#1083); worth another try. */
final class OrganisationSignInUnavailable extends \RuntimeException
{
}
