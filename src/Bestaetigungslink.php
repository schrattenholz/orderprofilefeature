<?php

namespace Schrattenholz\OrderProfileFeature;

use SilverStripe\Security\Member;

/**
 * Pruefschluessel fuer die Links in Bestaetigungsmails.
 *
 * Bis 2026-11-27 enthielten doubleoptin/confirm|deny/<ID> und groupconfirmation/confirm|deny/<ID>
 * nur die Mitgliedsnummer. Wer Nummern durchprobierte, konnte fremde Konten bestaetigen oder
 * loeschen -- und sich selbst den Wiederverkaeufer-Status (mit dessen Preisen) geben.
 *
 * Der Schluessel ist ein HMAC ueber Zweck, Nummer und E-Mail. Als geheimer Schluessel dient der
 * gespeicherte Passwort-Hash des Kontos: nur der Server kennt ihn, er ist je Konto verschieden,
 * und es braucht dafuer weder eine neue Datenbankspalte noch einen Eintrag in der .env.
 * Folge: Aendert ein Kunde sein Passwort, bevor ein Link benutzt wurde, wird der Link ungueltig.
 */
class Bestaetigungslink
{
    public const KUNDE = 'doubleoptin';
    public const GRUPPE = 'gruppe';

    public static function schluessel(Member $member, string $zweck): string
    {
        $geheim = (string)$member->Password . '|' . (string)$member->Salt;
        $daten = $zweck . '|' . $member->ID . '|' . strtolower((string)$member->Email);
        return substr(hash_hmac('sha256', $daten, $geheim), 0, 32);
    }

    public static function gueltig(?Member $member, string $zweck, ?string $schluessel): bool
    {
        if (!$member || !$member->exists() || !$schluessel || (string)$member->Password === '') {
            return false;
        }
        return hash_equals(self::schluessel($member, $zweck), (string)$schluessel);
    }
}
