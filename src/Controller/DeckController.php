<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Card;
use App\Entity\Deck;
use App\Entity\StudentAccount;
use App\Repository\CardRepository;
use App\Repository\DeckRepository;
use App\Study\DeckJson;
use App\Study\ReviewRating;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/decks', name: 'api_decks_', requirements: ['deckId' => '[1-9][0-9]{0,9}', 'cardId' => '[1-9][0-9]{0,9}'])]
final class DeckController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];
    private const CARD_FIELDS = ['front', 'back', 'sourcePages'];

    public function __construct(
        private readonly DeckRepository $decks,
        private readonly CardRepository $cards,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(#[CurrentUser] StudentAccount $account): JsonResponse
    {
        $counts = $this->cards->counts($account, $this->clock->now());

        return $this->json([
            'decks' => array_map(
                static fn (Deck $deck): array => DeckJson::deck($deck, $counts[$deck->getId()] ?? []),
                $this->decks->findForAccount($account),
            ),
        ]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->mutation(function () use ($request, $account): JsonResponse {
            $data = DeckJson::read($request, ['title']);
            $deck = new Deck($account, DeckJson::title($data['title'] ?? null));
            $this->em->persist($deck);
            $this->em->flush();

            return $this->json(DeckJson::deck($deck), 201);
        });
    }

    #[Route('/{deckId}', name: 'show', methods: ['GET'])]
    public function show(int $deckId, #[CurrentUser] StudentAccount $account): JsonResponse
    {
        $deck = $this->decks->findOwned($deckId, $account);

        return $deck === null ? $this->error('not_found', 404) : $this->json($this->deckData($deck));
    }

    #[Route('/{deckId}', name: 'update', methods: ['PATCH'])]
    #[Route('/{deckId}', name: 'delete', methods: ['DELETE'])]
    public function changeDeck(Request $request, int $deckId, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->mutation(function () use ($request, $deckId, $account): Response {
            $deck = $this->decks->findOwned($deckId, $account, forUpdate: true);
            if ($deck === null) {
                return $this->error('not_found', 404);
            }
            if ($request->isMethod('DELETE')) {
                $this->em->remove($deck);
                $this->em->flush();

                return new Response(status: 204, headers: self::HEADERS);
            }

            $data = DeckJson::read($request, ['title']);
            $deck->rename(DeckJson::title($data['title'] ?? null));
            $this->em->flush();

            return $this->json($this->deckData($deck));
        });
    }

    #[Route('/{deckId}/cards', name: 'list_cards', methods: ['GET'])]
    public function listCards(int $deckId, #[CurrentUser] StudentAccount $account): JsonResponse
    {
        $deck = $this->decks->findOwned($deckId, $account);

        return $deck === null ? $this->error('not_found', 404) : $this->json([
            'cards' => array_map(DeckJson::card(...), $this->cards->findForDeck($deck)),
        ]);
    }

    #[Route('/{deckId}/cards', name: 'create_card', methods: ['POST'])]
    public function createCard(Request $request, int $deckId, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->mutation(function () use ($request, $deckId, $account): JsonResponse {
            $deck = $this->decks->findOwned($deckId, $account, forUpdate: true);
            if ($deck === null) {
                return $this->error('not_found', 404);
            }
            if ($this->cards->count(['deck' => $deck]) >= DeckJson::MAX_CARDS) {
                return $this->error('deck_full', 409);
            }
            $content = DeckJson::cardContent(DeckJson::read($request, self::CARD_FIELDS));
            $card = new Card($deck, ...$content);
            $this->em->persist($card);
            $deck->touch();
            $this->em->flush();

            return $this->json(DeckJson::card($card), 201);
        });
    }

    #[Route('/{deckId}/cards/{cardId}', name: 'show_card', methods: ['GET'])]
    public function showCard(int $deckId, int $cardId, #[CurrentUser] StudentAccount $account): JsonResponse
    {
        $card = $this->cards->findOwned($cardId, $deckId, $account);

        return $card === null ? $this->error('not_found', 404) : $this->json(DeckJson::card($card));
    }

    #[Route('/{deckId}/cards/{cardId}', name: 'update_card', methods: ['PATCH'])]
    #[Route('/{deckId}/cards/{cardId}', name: 'delete_card', methods: ['DELETE'])]
    public function changeCard(Request $request, int $deckId, int $cardId, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->changeOwnedCard($deckId, $cardId, $account, function (Card $card) use ($request): Response {
            if ($request->isMethod('DELETE')) {
                $this->em->remove($card);
            } else {
                $data = DeckJson::read($request, self::CARD_FIELDS);
                if ($data === []) {
                    return $this->error('invalid_data', 400);
                }
                $card->updateContent(...DeckJson::cardContent($data, $card));
            }

            $card->getDeck()->touch();
            $this->em->flush();

            return $request->isMethod('DELETE')
                ? new Response(status: 204, headers: self::HEADERS)
                : $this->json(DeckJson::card($card));
        });
    }

    #[Route('/{deckId}/cards/{cardId}/review', name: 'review_card', methods: ['POST'])]
    public function reviewCard(Request $request, int $deckId, int $cardId, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->changeOwnedCard($deckId, $cardId, $account, function (Card $card) use ($request): JsonResponse {
            $data = DeckJson::read($request, ['rating', 'reviewCount']);
            $rating = is_string($data['rating'] ?? null) ? ReviewRating::tryFrom($data['rating']) : null;
            $count = $data['reviewCount'] ?? null;
            if ($rating === null || !is_int($count) || $count < 0) {
                return $this->error('invalid_data', 400);
            }

            if (!$card->review($rating, $count, $this->clock->now())) {
                return $this->error('review_conflict', 409);
            }

            $card->getDeck()->touch();
            $this->em->flush();

            return $this->json(['card' => DeckJson::card($card), 'deck' => $this->deckData($card->getDeck())]);
        });
    }

    #[Route('/{deckId}/export', name: 'export', methods: ['GET'])]
    public function export(int $deckId, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->em->getConnection()->transactional(function () use ($deckId, $account): JsonResponse {
            $deck = $this->decks->findOwned($deckId, $account, forUpdate: true);
            if ($deck === null) {
                return $this->error('not_found', 404);
            }

            $response = $this->json(DeckJson::export($deck, $this->cards->findForDeck($deck)));
            $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $response->headers->set('Content-Disposition', 'attachment; filename="deck-'.$deck->getExternalId().'.json"');

            return $response;
        });
    }

    #[Route('/import', name: 'import', methods: ['POST'])]
    public function import(Request $request, #[CurrentUser] StudentAccount $account): Response
    {
        return $this->mutation(function () use ($request, $account): JsonResponse {
            [$incoming, $cards] = DeckJson::import($request, $account);

            // Serialize same-account imports before checking for the external ID.
            $this->em->lock($account, LockMode::PESSIMISTIC_WRITE);
            $existing = $this->decks->findForImport($incoming->getExternalId(), $account);
            if ($existing !== null) {
                $saved = $this->cards->findForDeck($existing);
                if ($existing->getTitle() !== $incoming->getTitle() || $existing->getSchemaVersion() !== $incoming->getSchemaVersion()
                    || count($saved) !== count($cards)) {
                    return $this->error('import_conflict', 409);
                }
                foreach ($saved as $card) {
                    $candidate = $cards[$card->getExternalId()] ?? null;
                    if ($candidate === null || $card->getSchemaVersion() !== $candidate->getSchemaVersion()
                        || DeckJson::cardContentData($card) !== DeckJson::cardContentData($candidate)) {
                        return $this->error('import_conflict', 409);
                    }
                }

                return $this->json($this->deckData($existing));
            }

            $this->em->persist($incoming);
            foreach ($cards as $card) {
                $this->em->persist($card);
            }
            $this->em->flush();

            return $this->json($this->deckData($incoming), 201);
        });
    }

    private function changeOwnedCard(int $deckId, int $cardId, StudentAccount $account, callable $change): Response
    {
        return $this->mutation(function () use ($deckId, $cardId, $account, $change): Response {
            $deck = $this->decks->findOwned($deckId, $account, forUpdate: true);
            $card = $deck === null ? null : $this->cards->findOwned($cardId, $deckId, $account);

            return $card === null ? $this->error('not_found', 404) : $change($card);
        });
    }

    private function mutation(callable $operation): Response
    {
        try {
            return $this->em->getConnection()->transactional($operation);
        } catch (\InvalidArgumentException|\JsonException) {
            return $this->error('invalid_data', 400);
        } catch (UniqueConstraintViolationException) {
            return $this->error('conflict', 409);
        }
    }

    private function deckData(Deck $deck): array
    {
        $counts = $this->cards->counts($deck->getAccount(), $this->clock->now(), $deck);

        return DeckJson::deck($deck, $counts[$deck->getId()] ?? []);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, self::HEADERS);
    }

    private function error(string $code, int $status): JsonResponse
    {
        return $this->json(['error' => $code], $status);
    }
}
