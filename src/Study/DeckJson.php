<?php

declare(strict_types=1);

namespace App\Study;

use App\Entity\Card;
use App\Entity\Deck;
use App\Entity\StudentAccount;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final class DeckJson
{
    public const MAX_CARDS = 300;
    public const MAX_IMPORT_BYTES = 16 * 1024 * 1024;
    private const MAX_SOURCE_PAGES = 300;

    public static function read(Request $request, array $fields, int $maxBytes = 65536): array
    {
        $body = $request->getContent();
        if ($request->getContentTypeFormat() !== 'json' || strlen($body) > $maxBytes) {
            throw new \InvalidArgumentException();
        }

        return self::fields(json_decode($body, depth: 16, flags: JSON_THROW_ON_ERROR), $fields);
    }

    public static function title(mixed $value): string
    {
        return self::text($value, 255);
    }

    public static function cardContent(array $data, ?Card $card = null): array
    {
        $defaults = $card === null ? ['sourcePages' => []] : self::cardContentData($card);
        $data += $defaults;
        $pages = $data['sourcePages'];

        if (!is_array($pages) || !array_is_list($pages) || count($pages) > self::MAX_SOURCE_PAGES) {
            throw new \InvalidArgumentException();
        }
        foreach ($pages as $page) {
            if (!is_int($page) || $page < 1 || $page > 2147483647) {
                throw new \InvalidArgumentException();
            }
        }

        return [
            self::text($data['front'] ?? null, 4000),
            self::text($data['back'] ?? null, 4000),
            $pages,
        ];
    }

    /** @return array{Deck, array<string, Card>} */
    public static function import(Request $request, StudentAccount $account): array
    {
        $data = self::read($request, ['externalId', 'schemaVersion', 'updatedAt', 'title', 'cards'], self::MAX_IMPORT_BYTES);
        $deck = new Deck($account, self::title($data['title'] ?? null), self::importId($data));
        $cards = $data['cards'] ?? null;
        if (!is_array($cards) || count($cards) > self::MAX_CARDS) {
            throw new \InvalidArgumentException();
        }

        $byId = [];
        $hashes = [];
        foreach ($cards as $item) {
            $item = self::fields($item, ['externalId', 'schemaVersion', 'updatedAt', 'front', 'back', 'sourcePages']);
            [$front, $back, $pages] = self::cardContent($item);
            $card = new Card($deck, $front, $back, $pages, self::importId($item));
            $id = $card->getExternalId();
            $hash = $card->getContentHash();
            if (isset($byId[$id]) || isset($hashes[$hash])) {
                throw new \InvalidArgumentException();
            }
            $byId[$id] = $card;
            $hashes[$hash] = true;
        }

        return [$deck, $byId];
    }

    public static function deck(Deck $deck, array $counts = []): array
    {
        return ['id' => $deck->getId()] + self::deckContent($deck) + [
            'counts' => $counts ?: ['total' => 0, 'due' => 0, 'reviewed' => 0],
        ];
    }

    public static function card(Card $card): array
    {
        return ['id' => $card->getId()] + self::portableCard($card) + [
            'review' => [
                'count' => $card->getReviewCount(),
                'dueAt' => self::timestamp($card->getDueAt()),
                'lastRating' => $card->getLastRating()?->value,
            ],
        ];
    }

    /** @param list<Card> $cards */
    public static function export(Deck $deck, array $cards): array
    {
        return self::deckContent($deck) + ['cards' => array_map(self::portableCard(...), $cards)];
    }

    public static function cardContentData(Card $card): array
    {
        return ['front' => $card->getFront(), 'back' => $card->getBack(), 'sourcePages' => $card->getSourcePages()];
    }

    private static function deckContent(Deck $deck): array
    {
        return [
            'externalId' => $deck->getExternalId(),
            'schemaVersion' => $deck->getSchemaVersion(),
            'updatedAt' => self::timestamp($deck->getUpdatedAt()),
            'title' => $deck->getTitle(),
        ];
    }

    private static function portableCard(Card $card): array
    {
        return [
            'externalId' => $card->getExternalId(),
            'schemaVersion' => $card->getSchemaVersion(),
            'updatedAt' => self::timestamp($card->getUpdatedAt()),
        ] + self::cardContentData($card);
    }

    private static function timestamp(?\DateTimeImmutable $value): ?string
    {
        return $value?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    private static function fields(mixed $value, array $fields): array
    {
        if (!$value instanceof \stdClass || array_diff(array_keys(get_object_vars($value)), $fields) !== []) {
            throw new \InvalidArgumentException();
        }

        return get_object_vars($value);
    }

    private static function text(mixed $value, int $maxLength): string
    {
        if (!is_string($value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
            || preg_match('/\S/u', $value) !== 1 || mb_strlen(trim($value), 'UTF-8') > $maxLength) {
            throw new \InvalidArgumentException();
        }

        return $value;
    }

    private static function importId(array $data): string
    {
        $id = $data['externalId'] ?? null;
        if (($data['schemaVersion'] ?? null) !== 1 || !is_string($id) || !Uuid::isValid($id, Uuid::FORMAT_RFC_4122)) {
            throw new \InvalidArgumentException();
        }
        if (array_key_exists('updatedAt', $data)) {
            $value = $data['updatedAt'];
            $date = is_string($value) && !str_contains($value, "\0")
                ? \DateTimeImmutable::createFromFormat(DATE_ATOM, $value)
                : false;
            if ($date === false || $date->format(DATE_ATOM) !== $value) {
                throw new \InvalidArgumentException();
            }
        }

        return $id;
    }
}
