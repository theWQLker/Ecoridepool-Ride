<?php

namespace Tests\Database;

use App\Models\Carpool;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * Le réglage de la connexion, le même que celui du site (App\Services\Database).
 * EN: connection settings, shared with the site.
 */
final class ConnectionTest extends DatabaseTestCase
{
    /**
     * Le compteur de MySQL prouve que la base exécute la requête préparée elle-même.
     * EN: MySQL's own counter only moves for real prepared statements.
     */
    #[TestDox('Le SQL et les valeurs partent séparément : la requête est préparée par la base')]
    public function testStatementsArePreparedByTheDatabase(): void
    {
        $before = $this->executed();
        $found = (new Carpool($this->db))->search(['pickup' => "Lyon' OR 1=1 -- "]);

        $this->assertSame([], $found);
        // Deux de plus : la recherche, puis la lecture du compteur elle-même.
        $this->assertSame($before + 2, $this->executed());
        $this->assertSame(0, $this->db->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    }

    /** Requêtes préparées exécutées par MySQL sur cette connexion. */
    private function executed(): int
    {
        return (int) $this->db->query("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetch()['Value'];
    }
}
