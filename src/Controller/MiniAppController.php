<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\StudentAccount;
use App\Max\MaxInitDataValidator;
use App\Repository\StudentAccountRepository;
use App\Security\MiniAppToken;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Twig\Environment;

final class MiniAppController
{
    public function __construct(private readonly Environment $twig)
    {
    }

    #[Route('/launch', name: 'mini_app_launch', methods: ['GET'])]
    public function launch(): Response
    {
        return new Response($this->twig->render('mini_app/launch.html.twig'), headers: [
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self' https://st.max.ru/js/max-web-app.js; connect-src 'self'; base-uri 'none'; form-action 'none'",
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
        $headers = ['Cache-Control' => 'no-store, private'];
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

        return new JsonResponse($tokens->issue($account), 200, $headers);
    }

    #[Route('/app', name: 'mini_app_shell', methods: ['GET'])]
    public function app(#[CurrentUser] StudentAccount $account): Response
    {
        return new Response($this->twig->render('mini_app/app.html.twig', ['login' => $account->getLogin()]), headers: [
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; form-action 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
