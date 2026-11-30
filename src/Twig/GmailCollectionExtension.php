<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Account;
use App\Service\Gmail\GmailCollection;
use App\Service\Mail\AccountServiceName;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Which Gmail accounts could collect an account's mail, and what to call an
 * account where its address does not tell it apart, for the Aliases
 * page. A function and not a template variable, because the page is drawn by
 * the settings controller and redrawn by every alias mutation.
 */
final class GmailCollectionExtension extends AbstractExtension
{
    public function __construct(
        private readonly GmailCollection    $collection,
        private readonly AccountServiceName $names,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('gmail_carriers', fn (Account $account): array => $this->collection->carriersFor($account, $account->usr)),
            new TwigFunction('gmail_shares_address', $this->collection->sharesAddress(...)),
            new TwigFunction('gmail_returnable', $this->collection->countReturnable(...)),
            new TwigFunction('account_service_name', $this->names->of(...)),
            new TwigFunction('account_title', $this->names->title(...)),
        ];
    }
}
