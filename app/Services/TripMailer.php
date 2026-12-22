<?php

namespace App\Services;

use App\Models\RideRequest;
use PDO;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/**
 * Les mails envoyés aux passagers d'un trajet.
 *
 * À appeler APRÈS la transaction, jamais dedans : un serveur de mails lent
 * garderait les verrous, et un mail parti ne s'annule pas avec un rollBack.
 *
 * Un mail est un plus : s'il ne part pas, l'action reste faite et le passager
 * voit la même information dans ses trajets. Aucune erreur ne sort d'ici.
 *
 * EN: emails to the passengers of a trip, sent after the commit. A failure is
 * logged and never breaks the action.
 */
class TripMailer
{
    /** Secondes d'attente au plus pour chaque réponse du serveur de mails. */
    private const TIMEOUT = 3;

    public function __construct(private PDO $db)
    {
    }

    /**
     * EN: the trip has arrived, passengers are asked to confirm it.
     *
     * @param int[] $bookingIds
     */
    public function arrived(array $bookingIds): void
    {
        $this->send($bookingIds, 'Votre trajet est terminé : tout s\'est bien passé ?', 'est arrivé à destination.

Rendez-vous dans votre espace EcoRide, page « Mes trajets », pour dire si tout s\'est bien passé. Le conducteur est payé après votre réponse. S\'il y a eu un problème, décrivez-le sur la même page : un employé étudiera votre demande.');
    }

    /**
     * EN: the driver canceled, passengers have been refunded.
     *
     * @param int[] $bookingIds
     */
    public function canceled(array $bookingIds): void
    {
        $this->send($bookingIds, 'Votre trajet est annulé par le conducteur', 'est annulé par le conducteur.

Vos crédits vous ont été rendus en entier. Vous pouvez chercher un autre trajet sur EcoRide.');
    }

    /**
     * @param int[] $bookingIds Réservations du même trajet.
     */
    private function send(array $bookingIds, string $subject, string $text): void
    {
        // Sans réglage, l'application marche et n'envoie rien.
        if (!getenv('MAIL_HOST') || $bookingIds === []) {
            return;
        }

        try {
            $contacts = (new RideRequest($this->db))->findContacts($bookingIds);
            $trip = $contacts[0];

            $mail = $this->connection();
            // Un seul message, en copie cachée : un passager ne voit pas
            // l'adresse des autres, et l'action n'attend qu'un envoi.
            // EN: one message in Bcc, so passengers never see each other.
            foreach ($contacts as $contact) {
                $mail->addBCC($contact['email']);
            }
            $mail->Subject = $subject;
            $mail->Body = "Bonjour,\n\nVotre trajet {$trip['pickup_location']} – {$trip['dropoff_location']} du "
                . date('d/m/Y à H:i', strtotime($trip['departure_time'])) . " $text\n\nL'équipe EcoRide";
            $mail->send();
        } catch (\Throwable $e) {
            // Le message d'erreur peut citer l'adresse d'un passager : elle n'a
            // rien à faire dans le journal. L'id suffit pour la retrouver.
            // EN: email addresses are stripped before logging.
            $reason = preg_replace(['/\S+@\S+/', '/\s+/'], ['[adresse]', ' '], $e->getMessage());
            error_log("Mail non envoyé (réservation {$bookingIds[0]}, " . count($bookingIds) . " au total) : $reason");
        }
    }

    /**
     * Réglages lus dans l'environnement. TLS obligatoire, comme pour la base :
     * sans lui, le mot de passe du serveur de mails passerait en clair.
     * MAIL_TLS=0 seulement pour le serveur local de démonstration.
     */
    private function connection(): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = getenv('MAIL_HOST');
        // 2525 : Render bloque 25, 465 et 587 sur son offre gratuite.
        $mail->Port = (int) (getenv('MAIL_PORT') ?: 2525);
        $mail->SMTPAutoTLS = false;
        $mail->SMTPSecure = getenv('MAIL_TLS') === '0' ? '' : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPAuth = (bool) getenv('MAIL_USER');
        $mail->Username = (string) getenv('MAIL_USER');
        $mail->Password = (string) getenv('MAIL_PASS');
        // Par défaut, PHPMailer attend jusqu'à 5 minutes. Et quand le serveur ne
        // répond plus, il passe au destinataire suivant et attend de nouveau : on
        // coupe au premier silence.
        // EN: give up at the first silence instead of waiting once per passenger.
        $smtp = new class extends SMTP {
            protected function get_lines()
            {
                $reply = parent::get_lines();
                if ($reply === '') {
                    $this->close();
                    throw new \RuntimeException('le serveur ne répond plus');
                }

                return $reply;
            }
        };
        $smtp->Timelimit = self::TIMEOUT;
        $mail->setSMTPInstance($smtp);
        $mail->Timeout = self::TIMEOUT;

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom((string) getenv('MAIL_FROM'), 'EcoRide');

        return $mail;
    }
}
