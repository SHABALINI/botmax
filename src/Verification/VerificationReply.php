<?php

declare(strict_types=1);

namespace App\Verification;

enum VerificationReply: string
{
    case LoginRequired = 'login_required';
    case CodeDelivered = 'code_delivered';
    case ReplyDelivered = 'reply_delivered';
    case Ignored = 'ignored';
    case Cooldown = 'cooldown';
    case CodeUnavailable = 'code_unavailable';
    case CodeExpired = 'code_expired';
    case InvalidCode = 'invalid_code';
    case AttemptsExhausted = 'attempts_exhausted';
    case LoginTaken = 'login_taken';
    case Confirmed = 'confirmed';
    case Launch = 'launch';
    case AlreadyVerified = 'already_verified';

    public function text(): ?string
    {
        return match ($this) {
            self::LoginRequired => 'Введи студенческий логин в формате studXXXXXX (шесть цифр).',
            self::CodeDelivered, self::ReplyDelivered, self::Ignored => null,
            self::Cooldown => 'Между выдачами кода нужна пауза 60 секунд. Введи полученный код или чуть позже повтори логин.',
            self::CodeUnavailable => 'Код больше недействителен. Введи логин, чтобы получить новый код.',
            self::CodeExpired => 'Срок действия кода истёк. Введи логин, чтобы получить новый код.',
            self::InvalidCode => 'Неверный код. Проверь его и попробуй снова.',
            self::AttemptsExhausted => 'Попытки закончились. Введи логин, чтобы запросить новый код.',
            self::LoginTaken => 'Этот студенческий логин уже привязан к другому аккаунту MAX. Проверь логин или обратись в поддержку.',
            self::Confirmed => 'Логин подтверждён. Можешь открыть ФлешКонспект.',
            self::Launch => 'Аккаунт подтверждён. Можешь открыть ФлешКонспект.',
            self::AlreadyVerified => 'Аккаунт уже подтверждён, код больше недействителен. Отправь /start, чтобы открыть ФлешКонспект.',
        };
    }
}
