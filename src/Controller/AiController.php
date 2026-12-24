<?php

declare(strict_types=1);

namespace App\Controller;

use App\Ai\CardGenerator;
use App\Ai\GenerationFailed;
use App\Ai\GenerationQuota;
use App\Entity\StudentAccount;
use App\Repository\CardRepository;
use App\Repository\DeckRepository;
use App\Study\DeckJson;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

final class AiController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

    #[Route('/api/ai/generate-cards', name: 'api_ai_generate_cards', methods: ['POST'])]
    public function generate(
        #[\SensitiveParameter] Request $request,
        #[CurrentUser] StudentAccount $account,
        DeckRepository $decks,
        CardRepository $cards,
        CardGenerator $generator,
        GenerationQuota $quota,
    ): JsonResponse {
        if (!$generator->isConfigured()) {
            return $this->error('ai_unavailable', 503);
        }
        try {
            $data = DeckJson::read($request, ['deck_id', 'text', 'count', 'request_id'], 128 * 1024);
            $id = $data['deck_id'] ?? null;
            $count = array_key_exists('count', $data) ? $data['count'] : $generator->maxCards;
            $requestId = $data['request_id'] ?? null;
            $text = DeckJson::text($data['text'] ?? null, $generator->maxTextLength);
            if (!is_int($id) || $id < 1 || !is_int($count) || $count < 1 || $count > $generator->maxCards
                || mb_strlen($text, 'UTF-8') > $generator->maxTextLength
                || (array_key_exists('request_id', $data) && (!is_string($requestId) || !Uuid::isValid($requestId, Uuid::FORMAT_RFC_4122)))) {
                return $this->error('invalid_data', 400);
            }
        } catch (\InvalidArgumentException|\JsonException) {
            return $this->error('invalid_data', 400);
        }

        $deck = $decks->findOwned($id, $account);
        if ($deck === null) {
            return $this->error('not_found', 404);
        }
        $remaining = DeckJson::MAX_CARDS - $cards->count(['deck' => $deck]);
        if ($remaining <= 0) {
            return $this->error('deck_full', 409);
        }

        try {
            $preview = $quota->run(
                $account,
                $requestId,
                hash('sha256', json_encode([$id, $count, $text], JSON_THROW_ON_ERROR)),
                static fn (): array => $generator->generate($text, min($count, $remaining)),
            );

            return new JsonResponse(['cards' => $preview], 200, self::HEADERS);
        } catch (GenerationFailed $error) {
            return $this->error($error->getMessage(), $error->getCode());
        }
    }

    private function error(string $code, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code], $status, self::HEADERS);
    }
}
