<?php

declare(strict_types=1);

namespace App\Verification;

use App\Entity\StudentAccount;
use App\Entity\VerificationCode;
use App\Entity\VerificationMessageReceipt;
use App\Max\MaxDeliveryFailed;
use App\Repository\StudentAccountRepository;
use App\Repository\VerificationCodeRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class StudentVerification
{
    private const COOLDOWN_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StudentAccountRepository $accounts,
        private readonly VerificationCodeRepository $codes,
        private readonly VerificationCodeDelivery $delivery,
        #[Autowire('%env(APP_SECRET)%')]
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    public function welcome(int $maxUserId, int $timestamp, bool $explicitStart = true): VerificationReply
    {
        $account = $this->accounts->findOneBy(['maxUserId' => $maxUserId]);
        if ($account !== null && $this->predatesLastBindingChange($account, $timestamp)) {
            return VerificationReply::Ignored;
        }

        if ($account?->isVerified()) {
            return $explicitStart ? VerificationReply::Launch : VerificationReply::Ignored;
        }

        return VerificationReply::LoginRequired;
    }

    public function handleMessage(
        int $maxUserId,
        string $receiptId,
        int $timestamp,
        #[\SensitiveParameter] string $text,
    ): VerificationReply {
        $input = strtolower(preg_replace('/\A\s+|\s+\z/u', '', $text) ?? '');
        $isLogin = preg_match(StudentAccount::LOGIN_PATTERN, $input) === 1;
        $isCode = preg_match('/\A[0-9]{6}\z/', $input) === 1;
        if (!$isLogin && !$isCode) {
            return $this->welcome($maxUserId, $timestamp, $input === '/start');
        }

        if (strlen($this->secret) < 32 || $this->secret === 'replace-with-a-generated-secret') {
            throw new MaxDeliveryFailed('Не настроен APP_SECRET для хэширования кода.');
        }

        try {
            return $this->em->wrapInTransaction(function () use ($maxUserId, $input, $isLogin, $receiptId, $timestamp): VerificationReply {
                // Блокировка аккаунта сериализует выдачу, проверку и повторную доставку.
                [$account, $created] = $this->accounts->getOrCreateForUpdate($maxUserId, new \DateTimeImmutable());
                $outdated = !$created && $this->predatesLastBindingChange($account, $timestamp);
                if ($outdated && !$account->isVerified()) {
                    return VerificationReply::Ignored;
                }

                $receipt = $this->em->find(VerificationMessageReceipt::class, $receiptId);
                if ($receipt !== null) {
                    return $receipt->getReply();
                }
                if ($outdated) {
                    return VerificationReply::Ignored;
                }

                $now = new \DateTimeImmutable();
                $reply = $isLogin
                    ? $this->issueCode($account, $input, $now)
                    : $this->verifyCode($account, $input, $now);

                $this->em->createQuery('DELETE FROM '.VerificationMessageReceipt::class.' receipt WHERE receipt.receivedAt < :cutoff')
                    ->setParameter('cutoff', $now->modify('-1 day'), Types::DATETIMETZ_IMMUTABLE)
                    ->execute();
                $this->em->persist(new VerificationMessageReceipt($receiptId, $reply, $now));

                return $reply;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Уникальный индекс окончательно решает, кто подтвердил логин первым.
            if (!$isCode || !str_contains($exception->getMessage(), '"uniq_student_account_login"')) {
                throw $exception;
            }

            return VerificationReply::LoginTaken;
        }
    }

    private function predatesLastBindingChange(StudentAccount $account, int $timestamp): bool
    {
        return $timestamp < $account->getUpdatedAt()->getTimestamp() * 1000;
    }

    private function issueCode(StudentAccount $account, string $login, \DateTimeImmutable $now): VerificationReply
    {
        if ($account->isVerified()) {
            return VerificationReply::Launch;
        }

        $previous = $this->codes->latestFor($account);
        if ($previous !== null && $previous->getCreatedAt()->getTimestamp() + self::COOLDOWN_SECONDS > $now->getTimestamp()) {
            return VerificationReply::Cooldown;
        }

        if ($this->accounts->findOneBy(['login' => $login]) !== null) {
            return VerificationReply::LoginTaken;
        }

        do {
            $code = sprintf('%06d', random_int(0, 999999));
        } while ($previous !== null && $this->matches($previous, $code));

        $this->codes->deleteFor($account);
        $this->em->persist(new VerificationCode(
            $account,
            $login,
            $this->hashCode($account, $login, $code),
            $now->modify('+5 minutes'),
            self::MAX_ATTEMPTS,
            $now,
        ));

        // Если доставка не удалась, откат сохраняет предыдущий код и не запускает cooldown.
        $this->em->flush();
        $this->delivery->send($account->getMaxUserId(), $login, $code);

        return VerificationReply::CodeDelivered;
    }

    private function verifyCode(
        StudentAccount $account,
        #[\SensitiveParameter] string $code,
        \DateTimeImmutable $now,
    ): VerificationReply {
        if ($account->isVerified()) {
            return VerificationReply::AlreadyVerified;
        }

        $pending = $this->codes->latestFor($account);
        if ($pending === null || $pending->getConsumedAt() !== null) {
            return VerificationReply::CodeUnavailable;
        }
        if ($pending->getExpiresAt() <= $now) {
            return VerificationReply::CodeExpired;
        }
        if ($pending->getAttemptsCount() >= $pending->getMaxAttempts()) {
            return VerificationReply::AttemptsExhausted;
        }

        $pending->recordAttempt();
        if (!$this->matches($pending, $code)) {
            return $pending->getAttemptsCount() >= $pending->getMaxAttempts()
                ? VerificationReply::AttemptsExhausted
                : VerificationReply::InvalidCode;
        }

        $account->confirmLogin($pending->getRequestedLogin(), $now);
        $pending->consume($now);

        return VerificationReply::Confirmed;
    }

    private function matches(VerificationCode $pending, #[\SensitiveParameter] string $code): bool
    {
        return hash_equals($pending->getCodeHash(), $this->hashCode($pending->getAccount(), $pending->getRequestedLogin(), $code));
    }

    private function hashCode(
        StudentAccount $account,
        string $login,
        #[\SensitiveParameter] string $code,
    ): string {
        return hash_hmac('sha256', 'verification-code:v1:'.$account->getMaxUserId().':'.$login.':'.$code, $this->secret);
    }
}
