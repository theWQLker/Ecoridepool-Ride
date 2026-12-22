<?php

namespace App\Services;

use MongoDB\Client as MongoClient;
use MongoDB\Collection;

/**
 * PrefsService
 *
 * FR : Accès paresseux (lazy) aux préférences utilisateur stockées dans
 *      MongoDB Atlas. La connexion n'est ouverte qu'au premier appel réel,
 *      jamais au bootstrap. Toute panne de Mongo (cluster Atlas en pause,
 *      réseau, TLS) est interceptée : on journalise puis on dégrade
 *      proprement (null / false). Une panne Mongo ne doit JAMAIS faire
 *      tomber une route MySQL (auth, trajets, réservations).
 *
 * EN : Lazy accessor for user preferences stored in MongoDB Atlas. The
 *      connection is opened only on the first real call — never at
 *      bootstrap. Any Mongo failure (paused Atlas free tier, network, TLS)
 *      is caught: we log, then degrade gracefully (null / false). A Mongo
 *      outage must NEVER take down a MySQL-backed route (auth, trips,
 *      bookings).
 */
class PrefsService
{
    /** @var string  URI de connexion Atlas • Atlas connection URI */
    private string $uri;

    /** @var Collection|null  Collection résolue paresseusement • Lazily resolved collection */
    private ?Collection $collection = null;

    /** @var bool  Vrai si la dernière tentative Mongo a échoué • True if last Mongo attempt failed */
    private bool $unavailable = false;

    /**
     * FR : On ne fait QUE mémoriser l'URI ici. Aucune connexion, aucune
     *      instanciation du client Mongo — le constructeur doit rester
     *      instantané et infaillible pour ne pas plomber le bootstrap.
     * EN : We ONLY store the URI here. No connection, no Mongo client
     *      instantiation — the constructor must stay instant and
     *      infallible so it never poisons bootstrap.
     */
    public function __construct(string $uri)
    {
        $this->uri = $uri;
    }

    /**
     * FR : Construit (une seule fois) la collection Mongo. La construction
     *      du client est paresseuse côté driver ; on borne malgré tout la
     *      sélection de serveur à 3 s pour qu'un Atlas en pause dégrade vite
     *      au lieu de bloquer ~30 s et d'épuiser les workers web.
     * EN : Builds (once) the Mongo collection. The driver client is itself
     *      lazy; we still cap server selection at 3s so a paused Atlas
     *      degrades fast instead of hanging ~30s and starving web workers.
     *
     * @return Collection|null  La collection, ou null si l'init échoue.
     */
    private function collection(): ?Collection
    {
        if ($this->collection !== null) {
            return $this->collection;
        }

        try {
            if (trim($this->uri) === '') {
                throw new \RuntimeException('MONGO_URI is empty');
            }

            $client = new MongoClient(
                $this->uri,
                // FR : Options URI — échec RAPIDE si Atlas est en pause.
                //   - serverSelectionTimeoutMS borne les tentatives de sélection
                //   - connectTimeoutMS borne le TCP/handshake en cours (sinon il
                //     domine à ~10 s par défaut et fait traîner chaque requête)
                //   - socketTimeoutMS borne une opération établie
                // EN : URI options — fail FAST when Atlas is paused.
                //   serverSelectionTimeoutMS bounds selection retries;
                //   connectTimeoutMS bounds the in-flight TCP/handshake (else it
                //   dominates at the ~10s default and drags out every request);
                //   socketTimeoutMS bounds an established operation.
                [
                    'serverSelectionTimeoutMS' => 3000,
                    'connectTimeoutMS'         => 3000,
                    'socketTimeoutMS'          => 3000,
                ]
                // FR : pas de tlsInsecure. Le pilote vérifie le certificat
                //   d'Atlas contre les CA du système, sinon un serveur
                //   intercalé recevrait les identifiants Mongo.
                // EN : no tlsInsecure. The driver checks Atlas's certificate
                //   against the system CAs; otherwise a man-in-the-middle
                //   would receive the Mongo credentials.
            );

            $this->collection = $client
                ->selectDatabase('ecoridepool')
                ->selectCollection('user_preferences');

            return $this->collection;
        } catch (\Throwable $e) {
            $this->unavailable = true;
            error_log('[PrefsService] Mongo init failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * FR : Indique si la dernière opération a échoué (Mongo injoignable).
     *      Permet à la vue d'afficher « préférences momentanément
     *      indisponibles » plutôt qu'un faux « non renseigné ».
     * EN : Whether the last operation failed (Mongo unreachable). Lets the
     *      view show "preferences temporarily unavailable" instead of a
     *      misleading "not set".
     */
    public function isUnavailable(): bool
    {
        return $this->unavailable;
    }

    /**
     * Vrai si le cluster MongoDB répond à la commande ping. Utilisé par /health.
     *
     * Le client Mongo est paresseux : créer la collection ne prouve pas que
     * le cluster répond, d'où un vrai aller-retour. Ce ping régulier a aussi
     * un effet voulu : il garde actif le cluster Atlas gratuit, qui se met en
     * pause après une période sans activité.
     * Aucune exception ne sort : l'erreur va au journal, pas au client.
     */
    public function ping(): bool
    {
        $collection = $this->collection();
        if ($collection === null) {
            return false;
        }

        try {
            $collection->getManager()->executeCommand(
                'admin',
                new \MongoDB\Driver\Command(['ping' => 1])
            );
            return true;
        } catch (\Throwable $e) {
            error_log('[PrefsService] ping failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * FR : Récupère le tableau de préférences d'un utilisateur.
     *      ATTENTION : on NE force PAS le type de $userId. Les documents
     *      existants ont été écrits avec l'id tel quel (souvent une chaîne
     *      issue de PDO côté profil, un int côté covoiturage). Mongo est
     *      strict sur le type dans les filtres ; caster ici casserait les
     *      lectures. On passe donc $userId verbatim, comme l'ancien code.
     * EN : Fetch a user's preferences array.
     *      NOTE: we do NOT coerce $userId. Existing documents were written
     *      with the id as-is (often a PDO string from the profile path, an
     *      int from the carpool path). Mongo filters are type-strict, so
     *      casting here would break reads. We pass $userId verbatim, exactly
     *      like the old code did.
     *
     * @param int|string $userId
     * @return array|null  Les préférences, [] si aucune, null si Mongo KO.
     */
    public function getPreferences($userId): ?array
    {
        $this->unavailable = false;

        $collection = $this->collection();
        if ($collection === null) {
            return null; // unavailable déjà positionné • already flagged
        }

        try {
            $doc = $collection->findOne(['user_id' => $userId]);
            if ($doc === null || !isset($doc['preferences'])) {
                return []; // pas de prefs ≠ panne • no prefs ≠ outage
            }
            // Normalise BSON -> array PHP simple • flatten BSON to plain array
            return json_decode(json_encode($doc['preferences']), true);
        } catch (\Throwable $e) {
            $this->unavailable = true;
            error_log('[PrefsService] getPreferences failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * FR : Upsert des préférences d'un utilisateur.
     * EN : Upsert a user's preferences.
     *
     * @param int|string $userId  Passé verbatim (voir getPreferences).
     * @return bool  true si sauvegardé, false si Mongo injoignable.
     */
    public function savePreferences($userId, array $preferences): bool
    {
        $this->unavailable = false;

        $collection = $this->collection();
        if ($collection === null) {
            return false;
        }

        try {
            $collection->updateOne(
                ['user_id' => $userId],
                ['$set'    => ['preferences' => $preferences]],
                ['upsert'  => true]
            );
            return true;
        } catch (\Throwable $e) {
            $this->unavailable = true;
            error_log('[PrefsService] savePreferences failed: ' . $e->getMessage());
            return false;
        }
    }
}
