<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Domain\Helper\StoredSecretTarget;
use App\Entity\Mail\Account;
use App\Form\AccountType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Changing a managed mailbox's connection from an administrator's form: a
 * person's (#988) or an organisation's (#1092). A blank password keeps the
 * stored one only for the servers it was typed for, as on the owner's own
 * form (AccountController::edit()).
 *
 * Needs createForm() from AbstractController.
 */
trait EditsManagedMailbox
{
    /**
     * The form, handled. True as the second value when it was saved.
     *
     * @return array{0: FormInterface, 1: bool}
     */
    private function editManagedMailbox(
        Request $request,
        Account $account,
        string $action,
        EntityManagerInterface $entityManager,
        TranslatorInterface $translator,
    ): array {
        $existingPassword = $account->password;
        $existingTarget   = StoredSecretTarget::of($account);

        $form = $this->createForm(AccountType::class, $account, [
            'action'           => $action,
            'require_password' => false,
            'address_locked'   => true,
            'for_other_user'   => true,
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && $existingTarget !== StoredSecretTarget::of($account)) {
            foreach (['password', 'smtpPassword'] as $field) {
                $typed = $form->get($field)->getData();

                if ('smtpPassword' === $field && true !== $form->get('separateSmtpPassword')->getData()) {
                    continue;
                }

                if (null === $typed || '' === $typed) {
                    $form->get($field)->addError(new FormError($translator->trans('account.test.result.password_for_new_server')));
                }
            }
        }

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $submitted = $form->get('password')->getData();

            if (null === $submitted || '' === $submitted) {
                $account->password = $existingPassword;
            }

            $entityManager->flush();

            return [$form, true];
        }

        return [$form, false];
    }
}
