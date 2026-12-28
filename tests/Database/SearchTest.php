<?php

namespace Tests\Database;

use App\Models\Carpool;
use App\Services\CarpoolSearch;
use App\Services\CarpoolService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * La recherche de trajets : date, filtres, jour le plus proche, saisies aberrantes.
 * EN: trip search: date, filters, closest day, unreadable input.
 */
final class SearchTest extends DatabaseTestCase
{
    /** Une ville qui n'existe que dans ce test : les autres trajets ne gênent pas. */
    private string $city;

    protected function setUp(): void
    {
        parent::setUp();
        $this->city = 'Ville ' . bin2hex(random_bytes(6));
    }

    #[TestDox('La date garde les trajets de ce jour, du matin au soir')]
    public function testDateKeepsTheWholeDay(): void
    {
        $this->publish(['departure_time' => $this->day(10) . 'T00:00']);
        $this->publish(['departure_time' => $this->day(10) . 'T23:59']);
        $this->publish(['departure_time' => $this->day(11) . 'T00:00']);

        $this->assertCount(2, $this->search(['date' => $this->day(10)]));
        $this->assertCount(3, $this->search([]));
    }

    /** Le trajet du test : 10 crédits, 130 minutes, voiture électrique, noté 4,5. */
    #[TestDox('Filtre : $_dataName')]
    #[DataProvider('filters')]
    public function testFilter(array $matching, array $excluding): void
    {
        $this->publish();
        $this->db->prepare('UPDATE users u JOIN carpools c ON c.driver_id = u.id SET u.driver_rating = 4.5 WHERE c.pickup_location = ?')
            ->execute([$this->city]);

        $this->assertCount(1, $this->search($matching));
        $this->assertCount(0, $this->search($excluding));
    }

    public static function filters(): array
    {
        return [
            'prix maximum, limite comprise' => [['max_price' => '10'], ['max_price' => '9']],
            'durée maximum en heures' => [['max_duration' => '3'], ['max_duration' => '2']],
            'note minimum' => [['min_rating' => '4'], ['min_rating' => '5']],
            'places demandées' => [['min_seats' => '3'], ['min_seats' => '4']],
            'arrivée' => [['dropoff' => 'dij'], ['dropoff' => 'Nice']],
            '« % » est un caractère comme un autre' => [['dropoff' => 'Dijon'], ['dropoff' => 'D%n']],
        ];
    }

    #[TestDox('Écologique : $_dataName')]
    #[DataProvider('ecoFilters')]
    public function testEcoFilter(array $query, array $energies): void
    {
        foreach (['electric', 'hybrid', 'gasoline', 'diesel'] as $energy) {
            $this->publish(energy: $energy);
        }

        $this->assertEqualsCanonicalizing($energies, array_column($this->search($query), 'energy_type'));
    }

    public static function ecoFilters(): array
    {
        return [
            'électrique et hybride' => [['eco' => '1'], ['electric', 'hybrid']],
            'sans les hybrides, électrique seulement' => [['eco' => '1', 'no_hybrid' => '1'], ['electric']],
            '« sans les hybrides » seul ne change rien' => [['no_hybrid' => '1'], ['electric', 'hybrid', 'gasoline', 'diesel']],
        ];
    }

    #[TestDox('« Sans les hybrides » se cumule avec les autres filtres et avec le jour le plus proche')]
    public function testNoHybridCombines(): void
    {
        $this->publish(['departure_time' => $this->day(9) . 'T08:00', 'price_per_seat' => '6'], 'hybrid');
        $this->publish(['departure_time' => $this->day(12) . 'T08:00', 'price_per_seat' => '10']);
        $this->publish(['departure_time' => $this->day(14) . 'T08:00', 'price_per_seat' => '6']);

        $this->assertCount(2, $this->search(['eco' => '1', 'max_price' => '6']));
        $this->assertCount(1, $this->search(['eco' => '1', 'no_hybrid' => '1', 'max_price' => '6']));

        $query = ['date' => $this->day(10), 'max_price' => '6', 'eco' => '1'];
        $this->assertSame([$this->day(9), 1], $this->nearest($query));
        $this->assertSame([$this->day(14), 1], $this->nearest($query + ['no_hybrid' => '1']));
    }

    #[TestDox('« Sans les hybrides » compte comme un filtre, et seulement avec « Écologique »')]
    public function testNoHybridIsCountedAndCleared(): void
    {
        $both = new CarpoolSearch(['pickup' => 'Lyon', 'eco' => '1', 'no_hybrid' => '1']);
        $this->assertSame(['pickup' => 'Lyon', 'eco' => '1', 'no_hybrid' => '1'], $both->criteria);
        $this->assertSame(2, $both->filterCount());
        $this->assertSame(['pickup' => 'Lyon'], $both->withoutFilters());

        // Sans la case principale, la valeur n'est pas lue, même illisible.
        foreach (['1', 'oui'] as $value) {
            $alone = new CarpoolSearch(['no_hybrid' => $value]);
            $this->assertSame([[], [], [], 0], [$alone->criteria, $alone->errors, $alone->typed, $alone->filterCount()]);
        }
    }

    #[TestDox('La liste marque l’électrique et l’hybride, garde le filtre dans ses liens et l’énergie en mots')]
    public function testListShowsTheEnergy(): void
    {
        foreach (['electric', 'hybrid', 'gasoline'] as $energy) {
            $this->publish(energy: $energy);
        }

        $page = (string) $this->send('GET', '/carpools?' . http_build_query(['pickup' => $this->city]))->getBody();
        $this->assertSame(1, substr_count($page, 'class="trajet electrique"'));
        $this->assertSame(1, substr_count($page, 'class="trajet hybride"'));
        $this->assertSame(1, substr_count($page, 'class="trajet"'));
        foreach (['électrique', 'hybride', 'essence'] as $word) {
            $this->assertStringContainsString("Renault Zoe, $word", $page);
        }
        $this->assertSame(1, substr_count($page, 'Voyage écologique'));

        $page = (string) $this->send('GET', '/carpools?' . http_build_query(['pickup' => $this->city, 'eco' => '1', 'no_hybrid' => '1']))->getBody();
        $this->assertStringContainsString('eco=1&amp;no_hybrid=1"', $page);
        $this->assertStringContainsString('(2)', $page);
        $this->assertStringNotContainsString('class="trajet hybride"', $page);
    }

    #[TestDox('Page du trajet, « Voyage écologique » : $energy donne « $answer »')]
    #[DataProvider('ecoAnswers')]
    public function testDetailSaysHowEcological(string $energy, string $answer): void
    {
        $this->publish(energy: $energy);
        $id = $this->search([])[0]['id'];

        $page = (string) $this->send('GET', "/carpools/$id?eco=1&no_hybrid=1")->getBody();

        $this->assertStringContainsString("<dt>Voyage écologique</dt><dd>$answer</dd>", $page);
        // « Retour aux résultats » retrouve les deux cases.
        $this->assertStringContainsString('href="/carpools?eco=1&amp;no_hybrid=1"', $page);
    }

    public static function ecoAnswers(): array
    {
        return [['electric', 'Oui'], ['hybrid', 'En partie (hybride)'], ['gasoline', 'Non'], ['diesel', 'Non']];
    }

    #[TestDox('Un conducteur sans note n’apparaît pas quand une note est demandée')]
    public function testUnratedDriverIsLeftOut(): void
    {
        $this->publish();

        $this->assertCount(1, $this->search([]));
        $this->assertCount(0, $this->search(['min_rating' => '1']));
    }

    #[TestDox('Le jour le plus proche respecte les filtres et compte les trajets')]
    public function testNearestDay(): void
    {
        $this->publish(['departure_time' => $this->day(9) . 'T08:00', 'price_per_seat' => '10']);
        $this->publish(['departure_time' => $this->day(14) . 'T08:00', 'price_per_seat' => '6']);
        $this->publish(['departure_time' => $this->day(14) . 'T18:00', 'price_per_seat' => '5']);

        $this->assertSame([$this->day(9), 1], $this->nearest(['date' => $this->day(10)]));
        // Un trajet existe avant, mais celui d'après est plus proche.
        $this->assertSame([$this->day(14), 2], $this->nearest(['date' => $this->day(13)]));
        $this->assertSame([$this->day(14), 2], $this->nearest(['date' => $this->day(10), 'max_price' => '6']));
        $this->assertNull($this->nearest(['date' => $this->day(10), 'max_price' => '1']));
    }

    #[TestDox('La page propose le jour le plus proche')]
    public function testPageOffersTheNearestDay(): void
    {
        $this->publish(['departure_time' => $this->day(9) . 'T08:00']);

        $response = $this->send('GET', '/carpools?' . http_build_query(['pickup' => $this->city, 'date' => $this->day(10)]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Aucun trajet', (string) $response->getBody());
        $this->assertStringContainsString('date=' . $this->day(9), (string) $response->getBody());
    }

    #[TestDox('Critère illisible : 400 et une phrase, jamais une erreur 500 ($_dataName)')]
    #[DataProvider('unreadableCriteria')]
    public function testUnreadableCriterionIsRefused(string $query, string $message): void
    {
        $response = $this->send('GET', '/carpools?' . $query);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString($message, (string) $response->getBody());
    }

    public static function unreadableCriteria(): array
    {
        return [
            '31 février' => ['date=2027-02-31', 'Date :'],
            'date en texte' => ['date=demain', 'Date :'],
            'prix en texte' => ['max_price=abc', 'Prix maximum :'],
            'prix négatif' => ['max_price=-5', 'Prix maximum :'],
            'durée énorme' => ['max_duration=99999999999999999999', 'Durée maximale :'],
            'note hors limites' => ['min_rating=6', 'Note minimale :'],
            'case « Écologique » inconnue' => ['eco=2', 'Écologique :'],
            'case « sans les hybrides » inconnue' => ['eco=1&no_hybrid=oui', 'Sans les hybrides :'],
            'case « sans les hybrides » en tableau' => ['eco=1&no_hybrid[]=1', 'Sans les hybrides :'],
            'tableau au lieu d’un texte' => ['pickup[]=Lyon', 'Départ :'],
            'texte mal encodé' => ['pickup=%FF', 'Départ :'],
            'ville trop longue' => ['dropoff=' . str_repeat('a', 300), 'Arrivée :'],
        ];
    }

    #[TestDox('« 5 h » est proposé dans la liste des durées, et reste choisi après la recherche')]
    public function testFiveHoursIsOffered(): void
    {
        $this->assertStringContainsString('<option value="5">5 h</option>', (string) $this->send('GET', '/carpools')->getBody());
        $this->assertStringContainsString('<option value="5" selected>5 h</option>', (string) $this->send('GET', '/carpools?max_duration=5')->getBody());

        $this->publish(['duration_min' => '300']);
        $this->assertCount(1, $this->search(['max_duration' => '5']));
        $this->assertCount(0, $this->search(['max_duration' => '4']));
    }

    #[TestDox('Une ville écrite en HTML s’affiche comme du texte')]
    public function testTypedTextIsEscaped(): void
    {
        $body = (string) $this->send('GET', '/carpools?pickup=' . rawurlencode('<script>x</script>'))->getBody();

        $this->assertStringNotContainsString('<script>x', $body);
        $this->assertStringContainsString('&lt;script&gt;x', $body);
    }

    /** Publie un trajet au départ de la ville du test, renvoie le conducteur. */
    private function publish(array $changes = [], string $energy = 'electric'): int
    {
        $driverId = $this->createAccount('driver');
        (new CarpoolService($this->db))->publish(
            $driverId,
            $this->tripForm($driverId, $changes + ['pickup_location' => $this->city])
        );
        $this->db->prepare('UPDATE vehicles SET energy_type = ? WHERE driver_id = ?')->execute([$energy, $driverId]);

        return $driverId;
    }

    /** Dans $days jours, à Paris. */
    private function day(int $days): string
    {
        return substr(self::parisTime("+{$days} days"), 0, 10);
    }

    /** Passe par les mêmes contrôles que la page. */
    private function search(array $query): array
    {
        return (new Carpool($this->db))->search((new CarpoolSearch($query + ['pickup' => $this->city]))->criteria);
    }

    private function nearest(array $query): ?array
    {
        $day = (new Carpool($this->db))->nearestDay((new CarpoolSearch($query + ['pickup' => $this->city]))->criteria);

        return $day === null ? null : [$day['day'], (int) $day['trips']];
    }
}
