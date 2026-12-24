<?php

declare(strict_types=1);

namespace App\Controller;

use App\Ai\CardGenerator;
use App\Entity\PhotoJob;
use App\Entity\StudentAccount;
use App\Max\MaxInitDataValidator;
use App\Photo\PageStorage;
use App\Repository\StudentAccountRepository;
use App\Security\MiniAppToken;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\AccessToken\HeaderAccessTokenExtractor;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Twig\Environment;

final class MiniAppController
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private readonly Environment $twig)
    {
    }

    #[Route('/launch', name: 'mini_app_launch', methods: ['GET'])]
    public function launch(): Response
    {
        return new Response($this->twig->render('mini_app/launch.html.twig'), headers: self::PRIVATE_HEADERS + [
            'Content-Security-Policy' => "default-src 'none'; script-src 'self' https://st.max.ru/js/max-web-app.js; script-src-attr 'none'; style-src 'self'; img-src blob:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://max.ru https://*.max.ru",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    #[Route('/api/auth/max', name: 'mini_app_auth_max', methods: ['POST'])]
    public function exchange(
        #[\SensitiveParameter] Request $request,
        MaxInitDataValidator $validator,
        StudentAccountRepository $accounts,
        MiniAppToken $tokens,
    ): JsonResponse {
        $headers = self::PRIVATE_HEADERS;
        if (!$validator->isConfigured() || !$tokens->isConfigured()) {
            return new JsonResponse(['error' => 'auth_unavailable'], 503, $headers);
        }

        $body = $request->getContent();
        $data = strlen($body) <= 32768 ? json_decode($body, true, 16) : null;
        $initData = $data['initData'] ?? null;
        $maxUserId = is_string($initData) ? $validator->verifiedMaxUserId($initData) : null;
        if ($maxUserId === null) {
            return new JsonResponse(['error' => 'invalid_init_data'], 401, $headers);
        }

        $account = $accounts->findOneBy(['maxUserId' => $maxUserId]);
        if ($account === null || !$account->isVerified() || $account->getLogin() === null) {
            return new JsonResponse(['error' => 'student_binding_required'], 403, $headers);
        }

        return new JsonResponse($tokens->issue($account) + ['account_id' => $account->getId()], 200, $headers);
    }

    #[Route('/api/auth/refresh', name: 'mini_app_auth_refresh', methods: ['POST'])]
    public function refresh(Request $request, #[CurrentUser] StudentAccount $account, MiniAppToken $tokens): JsonResponse
    {
        $token = (new HeaderAccessTokenExtractor())->extractAccessToken($request);
        $renewed = $token === null ? null : $tokens->refresh($account, $token);

        return $renewed === null
            ? new JsonResponse(['error' => 'invalid_token'], 401, self::PRIVATE_HEADERS + ['WWW-Authenticate' => 'Bearer error="invalid_token"'])
            : new JsonResponse($renewed + ['account_id' => $account->getId()], headers: self::PRIVATE_HEADERS);
    }

    #[Route('/app', name: 'mini_app_shell', methods: ['GET'])]
    public function app(#[CurrentUser] StudentAccount $account, CardGenerator $generator): Response
    {
        return new Response($this->twig->render('mini_app/app.html.twig', [
            'login' => $account->getLogin(),
            'accountId' => $account->getId(),
            'ai' => $generator->isConfigured() ? [
                'maxTextLength' => $generator->maxTextLength,
                'maxCards' => $generator->maxCards,
                'maxPages' => PhotoJob::MAX_PAGES,
                'maxBytes' => PageStorage::MAX_BYTES,
                'maxSide' => PageStorage::MAX_SIDE,
                'batch' => PhotoJob::BATCH_SIZE,
            ] : null,
        ]), headers: self::PRIVATE_HEADERS + [
            'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
