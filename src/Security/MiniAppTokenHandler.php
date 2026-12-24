<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\StudentAccount;
use App\Repository\StudentAccountRepository;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final class MiniAppTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private readonly MiniAppToken $tokens,
        private readonly StudentAccountRepository $accounts,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $claims = $this->tokens->verifiedClaims($accessToken);
        if ($claims === null) {
            throw new BadCredentialsException();
        }

        $account = $this->accounts->find($claims['sub']);
        if ($account === null || !$account->isVerified() || $account->getMaxUserId() !== $claims['max_user_id']
            || $account->getLogin() !== $claims['student_code']) {
            throw new BadCredentialsException();
        }

        return new UserBadge($account->getUserIdentifier(), static fn (): StudentAccount => $account);
    }
}
