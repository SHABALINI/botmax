<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Deck;
use App\Entity\StudentAccount;
use App\Repository\CardRepository;
use App\Repository\DeckRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/decks', name: 'api_decks_')]
final class DeckController
{
    private const ID_PATTERN = '[1-9][0-9]{0,9}';
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly DeckRepository $decks)
    {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(#[CurrentUser] StudentAccount $account): JsonResponse
    {
        return new JsonResponse([
            'decks' => array_map(self::deckData(...), $this->decks->findForAccount($account)),
        ], headers: self::HEADERS);
    }

    #[Route('/{deckId}', name: 'show', requirements: ['deckId' => self::ID_PATTERN], methods: ['GET'])]
    public function show(int $deckId, #[CurrentUser] StudentAccount $account): JsonResponse
    {
        $deck = $this->decks->findOwned($deckId, $account);

        return $deck === null
            ? new JsonResponse(['error' => 'not_found'], 404, self::HEADERS)
            : new JsonResponse(self::deckData($deck), headers: self::HEADERS);
    }

    #[Route('/{deckId}/cards/{cardId}', name: 'show_card', requirements: ['deckId' => self::ID_PATTERN, 'cardId' => self::ID_PATTERN], methods: ['GET'])]
    public function showCard(int $deckId, int $cardId, #[CurrentUser] StudentAccount $account, CardRepository $cards): JsonResponse
    {
        $card = $cards->findOwned($cardId, $deckId, $account);
        if ($card === null) {
            return new JsonResponse(['error' => 'not_found'], 404, self::HEADERS);
        }

        return new JsonResponse([
            'id' => $card->getId(),
            'externalId' => $card->getExternalId(),
            'schemaVersion' => $card->getSchemaVersion(),
            'updatedAt' => $card->getUpdatedAt()->format(DATE_ATOM),
            'front' => $card->getFront(),
            'back' => $card->getBack(),
            'sourcePages' => $card->getSourcePages(),
        ], headers: self::HEADERS);
    }

    private static function deckData(Deck $deck): array
    {
        return [
            'id' => $deck->getId(),
            'externalId' => $deck->getExternalId(),
            'schemaVersion' => $deck->getSchemaVersion(),
            'updatedAt' => $deck->getUpdatedAt()->format(DATE_ATOM),
            'title' => $deck->getTitle(),
        ];
    }
}
