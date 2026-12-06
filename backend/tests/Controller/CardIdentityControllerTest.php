<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Card;
use App\Entity\CardIdentity;
use App\Entity\CardSet;
use App\Entity\Game;
use App\Entity\OwnedCard;

/**
 * The grouped catalog: the public list of identities, and what a signed-in
 * user owns of them.
 */
final class CardIdentityControllerTest extends AuthWebTestCase
{
    use SignsInAReader;

    private Game $game;
    private CardSet $set;
    private int $cardNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAReader($this->client, $this->em);

        $this->game = new Game('Game '.uniqid(), 'game-'.uniqid());
        $this->set = new CardSet($this->game, 'Set', 'SET-'.uniqid());
        $this->em->persist($this->game);
        $this->em->persist($this->set);
    }

    public function testListCountsTheCardsOfEachIdentity(): void
    {
        $pikachu = $this->persistIdentity('Pikachu', 25);
        $zekrom = $this->persistIdentity('Zekrom', 644);
        $this->persistIdentity('Bulbasaur', 1);
        $this->persistCard('Pikachu', $pikachu);
        $this->persistCard('Pikachu V', $pikachu);
        // Counts for both.
        $this->persistCard('Pikachu & Zekrom', $pikachu, $zekrom);
        $this->persistCard('Potion');
        $this->persistCard('Fire Energy');
        $this->em->flush();

        $this->client->request('GET', '/api/identities?game='.$this->game->getSlug());

        self::assertResponseIsSuccessful();
        $body = $this->responseBody();
        // In the game's own numbering.
        self::assertSame(['Bulbasaur', 'Pikachu', 'Zekrom'], array_column($body['data'], 'name'));
        self::assertSame([0, 3, 1], array_column($body['data'], 'cardCount'));
        self::assertSame(
            ['id' => (string) $pikachu->getId(), 'name' => 'Pikachu', 'sortOrder' => 25, 'gameSlug' => $this->game->getSlug(), 'cardCount' => 3, 'imageUrl' => null, 'identityImageUrl' => null],
            $body['data'][1],
        );
        self::assertSame(
            ['total' => 3, 'page' => 1, 'limit' => 20, 'totalPages' => 1, 'cardsWithoutIdentity' => 2],
            $body['meta'],
        );
    }

    /**
     * An identity is pictured by its first card: the earliest released,
     * among those that have a picture.
     */
    public function testListPicturesAnIdentityWithItsEarliestCardThatHasAPicture(): void
    {
        // A picture of its own does not take the place of that of a card here.
        $pikachu = $this->persistIdentity('Pikachu', 25)->setImageUrl('https://images.example.org/species/25.png');
        $zekrom = $this->persistIdentity('Zekrom', 644);
        $this->persistIdentity('Bulbasaur', 1);

        $recentSet = new CardSet($this->game, 'Recent', 'REC-'.uniqid())->setReleaseDate(new \DateTimeImmutable('2024-01-01'));
        $oldSet = new CardSet($this->game, 'Old', 'OLD-'.uniqid())->setReleaseDate(new \DateTimeImmutable('1999-01-01'));
        $undatedSet = new CardSet($this->game, 'Undated', 'AAA-'.uniqid());
        $this->em->persist($recentSet);
        $this->em->persist($oldSet);
        $this->em->persist($undatedSet);

        // Older still, but without picture: it cannot stand for the identity.
        $this->cardIn($oldSet, '001', null, $pikachu);
        $this->cardIn($oldSet, '010', 'https://images.example.org/old-10.webp', $pikachu);
        $this->cardIn($oldSet, '002', 'https://images.example.org/old-2.webp', $pikachu);
        $this->cardIn($recentSet, '001', 'https://images.example.org/recent-1.webp', $pikachu, $zekrom);
        // A set without date is not the first one, whatever its code.
        $this->cardIn($undatedSet, '001', 'https://images.example.org/undated-1.webp', $pikachu, $zekrom);
        $this->em->flush();

        $this->client->request('GET', '/api/identities?game='.$this->game->getSlug());

        self::assertSame(
            [
                'Bulbasaur' => null,
                // Card 2 of the old set comes before its card 10.
                'Pikachu' => 'https://images.example.org/old-2.webp',
                'Zekrom' => 'https://images.example.org/recent-1.webp',
            ],
            array_column($this->responseBody()['data'], 'imageUrl', 'name'),
        );
        self::assertSame(
            ['Bulbasaur' => null, 'Pikachu' => 'https://images.example.org/species/25.png', 'Zekrom' => null],
            array_column($this->responseBody()['data'], 'identityImageUrl', 'name'),
        );
    }

    /**
     * A group narrows everything about the identities at once: the list,
     * the totals, and what the user has started.
     */
    public function testAGroupNarrowsTheListTheGroupsOfTheGameAndTheProgress(): void
    {
        $user = $this->createUser();
        $bulbasaur = $this->persistIdentity('Bulbasaur', 1)->setGroup('Generation 1', 1);
        $this->persistIdentity('Pikachu', 25)->setGroup('Generation 1', 1);
        $chikorita = $this->persistIdentity('Chikorita', 152)->setGroup('Generation 2', 2);
        $this->persistIdentity('Unsorted', 9999);
        $this->em->persist(new OwnedCard($user, $this->persistCard('Bulbasaur', $bulbasaur), 'fr'));
        $this->em->persist(new OwnedCard($user, $this->persistCard('Chikorita', $chikorita), 'fr'));
        $this->em->persist(new OwnedCard($user, $this->persistCard('Potion'), 'fr'));
        $this->em->flush();
        $slug = $this->game->getSlug();

        // The groups of the game, in its order; an identity without group is in none.
        $this->client->request('GET', '/api/games/'.$slug.'/identity-groups');
        self::assertSame(
            [['name' => 'Generation 1', 'identityCount' => 2], ['name' => 'Generation 2', 'identityCount' => 1]],
            $this->responseBody(),
        );

        $this->client->request('GET', '/api/identities?'.http_build_query(['game' => $slug, 'group' => 'Generation 1']));
        $body = $this->responseBody();
        self::assertSame(['Bulbasaur', 'Pikachu'], array_column($body['data'], 'name'));
        self::assertSame(2, $body['meta']['total']);
        // Cards without identity belong to no group.
        self::assertSame(0, $body['meta']['cardsWithoutIdentity']);

        $this->login($user->getEmail());
        $token = $this->responseBody()['token'];
        $this->client->request('GET', '/api/collection/identities?'.http_build_query(['game' => $slug, 'group' => 'Generation 1']), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        $body = $this->responseBody();
        self::assertSame(2, $body['totalIdentities']);
        self::assertSame(1, $body['startedIdentities']);
        self::assertSame(0, $body['ownedWithoutIdentity']);
    }

    public function testListSearchesByNameAndPaginates(): void
    {
        foreach (['Fire Wyrm' => 1, 'Ice Wyrm' => 2, 'Storm Wyrm' => 3, 'Fox' => 4] as $name => $order) {
            $this->persistIdentity($name, $order);
        }
        $this->em->flush();

        $this->client->request('GET', '/api/identities?'.http_build_query(['game' => $this->game->getSlug(), 'q' => 'WYRM', 'limit' => 2, 'page' => 2]));

        $body = $this->responseBody();
        self::assertSame(['Storm Wyrm'], array_column($body['data'], 'name'));
        self::assertSame(3, $body['meta']['total']);
        self::assertSame(2, $body['meta']['totalPages']);
    }

    public function testListSearchesLikeWildcardsAsPlainCharacters(): void
    {
        $this->persistIdentity('Fire Wyrm', 1);
        $this->persistIdentity('Proto_Wyrm', 2);
        $this->em->flush();

        $this->client->request('GET', '/api/identities?'.http_build_query(['game' => $this->game->getSlug(), 'q' => '_']));

        self::assertSame(['Proto_Wyrm'], array_column($this->responseBody()['data'], 'name'));
    }

    public function testListPutsIdentitiesWithoutNumberAfterTheOthersByName(): void
    {
        $this->persistIdentity('Zebra', null);
        $this->persistIdentity('Numbered', 7);
        $this->persistIdentity('Ant', null);
        $this->em->flush();

        $this->client->request('GET', '/api/identities?game='.$this->game->getSlug());

        self::assertSame(['Numbered', 'Ant', 'Zebra'], array_column($this->responseBody()['data'], 'name'));
    }

    public function testListReturns422ForInvalidPagination(): void
    {
        $this->client->request('GET', '/api/identities?limit=0');

        self::assertResponseStatusCodeSame(422);
    }

    public function testShowReturnsOneIdentityAnd404ForAnUnknownOne(): void
    {
        $pikachu = $this->persistIdentity('Pikachu', 25);
        $this->em->flush();

        $this->client->request('GET', '/api/identities/'.$pikachu->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['id' => (string) $pikachu->getId(), 'name' => 'Pikachu', 'sortOrder' => 25], $this->responseBody());

        $this->client->request('GET', '/api/identities/01996a2e-0000-7000-8000-000000000000');

        self::assertResponseStatusCodeSame(404);
    }

    public function testOwnedCountsRequireAuthentication(): void
    {
        $this->client->request('GET', '/api/collection/identities', server: self::AS_A_VISITOR);

        self::assertResponseStatusCodeSame(401);
    }

    public function testOwnedCountsCardsOncePerIdentityWhateverTheLanguages(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $pikachu = $this->persistIdentity('Pikachu', 25);
        $zekrom = $this->persistIdentity('Zekrom', 644);
        $this->persistIdentity('Bulbasaur', 1);
        $first = $this->persistCard('Pikachu', $pikachu);
        $this->persistCard('Pikachu V', $pikachu);
        $both = $this->persistCard('Pikachu & Zekrom', $pikachu, $zekrom);
        $potion = $this->persistCard('Potion');
        $this->persistCard('Fire Energy');
        // One card in two languages is one card owned.
        $this->em->persist(new OwnedCard($user, $first, 'fr', 3));
        $this->em->persist(new OwnedCard($user, $first, 'ja'));
        $this->em->persist(new OwnedCard($user, $both, 'fr'));
        $this->em->persist(new OwnedCard($user, $potion, 'fr'));
        // Someone else's cards do not count.
        $this->em->persist(new OwnedCard($other, $this->persistCard('Pikachu ex', $pikachu), 'fr'));
        $this->em->flush();
        $this->login($user->getEmail());
        $token = $this->responseBody()['token'];

        $this->client->request('GET', '/api/collection/identities?game='.$this->game->getSlug(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        self::assertEquals(
            [
                // Three identities, two of them started: nothing owned of Bulbasaur.
                'totalIdentities' => 3,
                'startedIdentities' => 2,
                'ownedByIdentity' => [(string) $pikachu->getId() => 2, (string) $zekrom->getId() => 1],
                'ownedImageByIdentity' => [],
                'ownedWithoutIdentity' => 1,
            ],
            $this->responseBody(),
        );
    }

    public function testOwnedPictureIsThatOfTheFirstOwnedCardThatHasOne(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $pikachu = $this->persistIdentity('Pikachu', 25);
        $zekrom = $this->persistIdentity('Zekrom', 644);
        // The picture everyone gets: not owned here.
        $this->persistCard('Pikachu', $pikachu)->setImageUrl('https://images.test/first.webp');
        $withoutPicture = $this->persistCard('Pikachu V', $pikachu);
        $second = $this->persistCard('Pikachu VMAX', $pikachu)->setImageUrl('https://images.test/second.webp');
        $third = $this->persistCard('Pikachu ex', $pikachu)->setImageUrl('https://images.test/third.webp');
        $someoneElses = $this->persistCard('Zekrom', $zekrom)->setImageUrl('https://images.test/zekrom.webp');
        $this->em->persist(new OwnedCard($user, $third, 'fr'));
        $this->em->persist(new OwnedCard($user, $withoutPicture, 'fr'));
        $this->em->persist(new OwnedCard($user, $second, 'fr'));
        $this->em->persist(new OwnedCard($other, $someoneElses, 'fr'));
        $this->em->flush();
        $this->login($user->getEmail());
        $token = $this->responseBody()['token'];

        $this->client->request('GET', '/api/collection/identities?game='.$this->game->getSlug(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertSame(
            [(string) $pikachu->getId() => 'https://images.test/second.webp'],
            $this->responseBody()['ownedImageByIdentity'],
        );
    }

    public function testOwnedCountsOfSomeoneOwningNothingIsAnEmptyObject(): void
    {
        $user = $this->createUser();
        $this->persistIdentity('Pikachu', 25);
        $this->em->flush();
        $this->login($user->getEmail());
        $token = $this->responseBody()['token'];

        $this->client->request('GET', '/api/collection/identities?game='.$this->game->getSlug(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertSame(
            '{"totalIdentities":1,"startedIdentities":0,"ownedByIdentity":{},"ownedImageByIdentity":{},"ownedWithoutIdentity":0}',
            $this->client->getResponse()->getContent(),
        );
    }

    public function testStartedIdentitiesFollowTheSearchAndNotThePage(): void
    {
        $user = $this->createUser();
        foreach (['Fire Wyrm' => 1, 'Ice Wyrm' => 2, 'Storm Wyrm' => 3, 'Fox' => 4] as $name => $order) {
            $identity = $this->persistIdentity($name, $order);
            $card = $this->persistCard($name, $identity);
            if ('Ice Wyrm' !== $name) {
                $this->em->persist(new OwnedCard($user, $card, 'fr'));
            }
        }
        $this->em->flush();
        $this->login($user->getEmail());
        $token = $this->responseBody()['token'];

        // A page of one entry: the counts still cover every wyrm, and leave the fox out.
        $this->client->request(
            'GET',
            '/api/collection/identities?'.http_build_query(['game' => $this->game->getSlug(), 'q' => 'wyrm', 'limit' => 1]),
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token],
        );

        $body = $this->responseBody();
        self::assertSame(3, $body['totalIdentities']);
        self::assertSame(2, $body['startedIdentities']);
        self::assertCount(1, $body['ownedByIdentity']);
    }

    /**
     * What to print a stand-in of: the identities the user has no card of
     * their own for. A card showing several fills the pocket of none.
     */
    public function testMissingListsTheIdentitiesTheUserHasNoCardOfTheirOwnFor(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $bulbasaur = $this->persistIdentity('Bulbasaur', 1)->setGroup('Generation 1', 1);
        $pikachu = $this->persistIdentity('Pikachu', 25)->setGroup('Generation 1', 1)->setImageUrl('https://images.example.org/species/25.png');
        $zekrom = $this->persistIdentity('Zekrom', 644)->setGroup('Generation 5', 5);
        $this->persistIdentity('Chikorita', 152)->setGroup('Generation 2', 2);
        // The picture of a card is not that of the identity.
        $this->cardIn($this->set, '900', 'https://images.example.org/card.webp', $zekrom);
        $this->em->persist(new OwnedCard($user, $this->persistCard('Bulbasaur', $bulbasaur), 'fr'));
        // Owned, but shows two identities: both stay missing.
        $this->em->persist(new OwnedCard($user, $this->persistCard('Pikachu & Zekrom', $pikachu, $zekrom), 'fr'));
        // Someone else's card changes nothing.
        $this->em->persist(new OwnedCard($other, $this->persistCard('Pikachu', $pikachu), 'fr'));
        $this->em->flush();
        $slug = $this->game->getSlug();

        $this->client->request('GET', '/api/collection/identities/missing?game='.$slug, server: self::AS_A_VISITOR);
        self::assertResponseStatusCodeSame(401);

        $this->login($user->getEmail());
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->responseBody()['token']];

        $this->client->request('GET', '/api/collection/identities/missing?game='.$slug, server: $server);
        self::assertResponseIsSuccessful();
        $body = $this->responseBody();
        self::assertSame(['Pikachu', 'Chikorita', 'Zekrom'], array_column($body['data'], 'name'));
        // The picture of the identity itself, for the stand-in; that of a card, as in the catalogue.
        self::assertSame(['https://images.example.org/species/25.png', null, null], array_column($body['data'], 'identityImageUrl'));
        self::assertSame([null, null, 'https://images.example.org/card.webp'], array_column($body['data'], 'imageUrl'));
        self::assertSame(['total' => 3, 'page' => 1, 'limit' => 20, 'totalPages' => 1], $body['meta']);

        $this->client->request('GET', '/api/collection/identities/missing?'.http_build_query(['game' => $slug, 'group' => 'Generation 1']), server: $server);
        self::assertSame(['Pikachu'], array_column($this->responseBody()['data'], 'name'));
    }

    private function persistIdentity(string $name, ?int $sortOrder): CardIdentity
    {
        $identity = new CardIdentity($this->game, $name, 'identity-'.uniqid())->setSortOrder($sortOrder);
        $this->em->persist($identity);

        return $identity;
    }

    private function cardIn(CardSet $set, string $number, ?string $imageUrl, CardIdentity ...$identities): Card
    {
        $card = new Card($set, 'Card '.$number, $number)->setImageUrl($imageUrl);
        foreach ($identities as $identity) {
            $card->addIdentity($identity);
        }
        $this->em->persist($card);

        return $card;
    }

    private function persistCard(string $name, CardIdentity ...$identities): Card
    {
        $card = new Card($this->set, $name, sprintf('%03d', ++$this->cardNumber));
        foreach ($identities as $identity) {
            $card->addIdentity($identity);
        }
        $this->em->persist($card);

        return $card;
    }
}
