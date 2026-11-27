<?php

namespace Schrattenholz\OrderProfileFeature;

use SilverStripe\Security\Member;

/**
 * Die Passwortregel des Shops an einer Stelle: dieselbe Pruefung wie beim Speichern
 * (Member::password_validator(), konfiguriert in _config/passwords.yml) und ein
 * deutscher Hinweis, der zur Regel passt. Die Meldungen des Frameworks kommen je nach
 * Sprache des Shops auf Englisch und nennen die Regel nicht vollstaendig.
 */
class Passwortregel
{
    public const HINWEIS = 'Das Passwort ist zu einfach. Bitte verwende mindestens 8 Zeichen und mindestens drei dieser vier Arten: Kleinbuchstaben, Großbuchstaben, Ziffern, Sonderzeichen.';

    /** true, wenn das Passwort die Regel erfuellt. */
    public static function erfuellt(string $passwort, ?Member $member = null): bool
    {
        $pruefer = Member::password_validator();
        if (!$pruefer) {
            return strlen($passwort) >= 8;
        }
        return $pruefer->validate($passwort, $member ?: Member::create())->isValid();
    }
}
