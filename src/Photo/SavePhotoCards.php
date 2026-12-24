<?php

declare(strict_types=1);

namespace App\Photo;

use App\Ai\GenerationFailed;
use App\Entity\Card;
use App\Entity\PhotoJob;
use App\Repository\CardRepository;
use App\Study\DeckJson;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class SavePhotoCards
{
    public function __construct(private CardRepository $cards, private EntityManagerInterface $em)
    {
    }

    /** Caller holds the deck and job locks. */
    public function save(PhotoJob $job, Request $request): void
    {
        $data = DeckJson::read($request, ['cards', 'mode'], 4 * 1024 * 1024);
        $items = $data['cards'] ?? null;
        $mode = array_key_exists('mode', $data) ? $data['mode'] : 'all';
        if (!is_array($items) || !$items || count($items) > DeckJson::MAX_CARDS
            || !in_array($mode, ['all', 'one', 'skip'], true) || ($mode !== 'all' && count($items) !== 1)) {
            throw new \InvalidArgumentException();
        }
        $hash = hash('sha256', json_encode($mode === 'all' ? $items : [$mode, $items], JSON_THROW_ON_ERROR));
        if ($job->alreadySaved($hash)) {
            return;
        }
        if ($job->status() !== 'ready') {
            throw new GenerationFailed('photo_conflict', 409);
        }

        $deck = $job->deck();
        $results = $job->pendingCards();
        $seen = [];
        $pending = [];
        foreach ($items as $item) {
            $fields = DeckJson::fields($item, $mode === 'skip' ? ['index'] : ['index', 'front', 'back']);
            $index = $fields['index'] ?? null;
            if (!is_int($index) || $index < 0 || isset($seen[$index])) {
                throw new \InvalidArgumentException();
            }
            if ($mode !== 'all' && $job->resolved($index, $hash)) {
                return;
            }
            if (!isset($results[$index])) {
                throw new \InvalidArgumentException();
            }
            if ($mode === 'skip') {
                $job->resolve($index, $hash, 0);
                return;
            }
            $seen[$index] = true;
            [$front, $back] = DeckJson::cardContent($fields);
            $sources = $results[$index]['sourcePages'];
            $card = new Card($deck, $front, $back, $sources);
            $key = $card->getContentHash();
            if (isset($pending[$key])) {
                $card->updateContent($front, $back, array_merge($pending[$key]->getSourcePages(), $sources));
            }
            $pending[$key] = $card;
        }

        $existing = [];
        foreach ($this->cards->findForDeck($deck) as $card) {
            $existing[$card->getContentHash()] = true;
        }

        $pending = array_diff_key($pending, $existing);
        if (count($pending) + count($existing) > DeckJson::MAX_CARDS) {
            throw new GenerationFailed('deck_full', 409);
        }
        foreach ($pending as $card) {
            $this->em->persist($card);
        }
        if ($pending) {
            $deck->touch();
        }
        if ($mode === 'one') {
            $job->resolve($index, $hash, count($pending));
        } else {
            $job->finish($hash, count($pending));
        }
    }
}
