<?php

declare(strict_types=1);

namespace App\Jmap\Method\Settings;

use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Service\Settings\Catalogue\SettingsCatalogue;

/**
 * UserSettings/get (#1030): every user setting the web has, described so an
 * app can draw it, plus `tree`, the areas, pages and cards they sit in. Per
 * user, so no `accountId`. Text is in the person's language.
 */
final class UserSettingsGetMethod implements JmapMethod
{
    public function __construct(private readonly SettingsCatalogue $catalogue)
    {
    }

    public function name(): string
    {
        return 'UserSettings/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException('invalidArguments', 'UserSettings are per user, not per account; "accountId" is not accepted.');
        }

        $ids = $arguments['ids'] ?? null;

        if (null !== $ids && (false === is_array($ids) || false === array_is_list($ids))) {
            throw new MethodException('invalidArguments', '"ids" must be a list of setting ids, or null.');
        }

        $user     = $context->user;
        $list     = [];
        $notFound = [];

        $wanted = null === $ids ? array_keys($this->catalogue->settings()) : array_map('strval', $ids);

        foreach ($wanted as $id) {
            $setting = $this->catalogue->find($id);

            if (null === $setting) {
                $notFound[] = $id;
                continue;
            }

            $list[] = $this->catalogue->describe($user, $setting);
        }

        return [
            'state'    => $this->catalogue->state($user),
            'list'     => $list,
            'notFound' => $notFound,
            'tree'     => $this->catalogue->tree($user),
        ];
    }
}
