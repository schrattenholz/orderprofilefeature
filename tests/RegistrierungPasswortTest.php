<?php

namespace Schrattenholz\OrderProfileFeature\Tests;

use Schrattenholz\OrderProfileFeature\OrderCustomerGroup;
use Schrattenholz\OrderProfileFeature\Passwortregel;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Validation\PasswordValidator;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Member;

/**
 * Regressionstest: Registrierung ueber den Dialog (registerMember).
 *
 * Bis 2026-11-27 lehnte die SS6-Vorgabe (EntropyPasswordValidator) Passwoerter wie
 * "Worldscr8tcher" ab; write() warf eine ValidationException, niemand fing sie --
 * 500, der Dialog blieb ohne Meldung stehen (live 18x seit 2026-11-21).
 * Jetzt gilt die feste Regel aus _config/passwords.yml (8 Zeichen, 3 von 4 Arten),
 * und ein zu einfaches Passwort ergibt eine deutsche Meldung statt eines Absturzes.
 */
class RegistrierungPasswortTest extends FunctionalTest
{
    protected static $fixture_file = 'RegistrierungPasswortTest.yml';

    protected function setUp(): void
    {
        // SapphireTest schaltet die Passwortpruefung ab (Member::set_password_validator(null)).
        // Dieser Test soll aber genau die im Shop konfigurierte Regel pruefen: Klasse vorher lesen.
        $konfiguriert = Config::inst()->get(Injector::class, PasswordValidator::class);
        $klasse = is_array($konfiguriert) ? ($konfiguriert['class'] ?? null) : $konfiguriert;
        parent::setUp();
        Member::set_password_validator($klasse ? Injector::inst()->create($klasse) : null);
        foreach (SiteTree::get() as $seite) {
            $seite->publishSingle();
        }
    }

    protected function tearDown(): void
    {
        Member::set_password_validator(null);
        parent::tearDown();
    }

    public function testDieKonfigurierteRegelIstAktiv(): void
    {
        $this->assertNotNull(Member::password_validator(), 'im Test ist ein Passwortpruefer gesetzt');
    }

    private function registrieren(string $email, string $passwort, ?string $wiederholung = null): array
    {
        $person = [
            'CreateUserAccountCustomerGroup' => (string)$this->idFromFixture(OrderCustomerGroup::class, 'privat'),
            'Company' => '', 'Gender' => 'Frau', 'FirstName' => 'Erna', 'Surname' => 'Test',
            'PhoneNumber' => '0000', 'Email' => $email, 'ZIP' => '55444', 'City' => 'Dörrebach',
            'Street' => 'Teststraße 1',
            'CreateUserAccountPassword' => $passwort,
            'CreateUserAccountPasswordConfirm' => $wiederholung ?? $passwort,
            'privacypolicy' => 'on',
        ];
        $antwort = $this->get('home/registerMember?person=' . rawurlencode(json_encode($person)));
        $this->assertSame(200, $antwort->getStatusCode(), "Registrierung mit '$passwort': kein Serverfehler");
        $json = json_decode((string)$antwort->getBody(), true);
        $this->assertIsArray($json, 'JSON-Antwort');
        return $json;
    }

    public function testZuEinfachesPasswortGibtMeldungUndKeinKonto(): void
    {
        foreach (['sommer2026', 'Kurz1!', 'ALLES123'] as $i => $passwort) {
            $email = "einfach$i@test.example";
            $json = $this->registrieren($email, $passwort);
            $this->assertSame('error', $json['Status'], $passwort);
            $this->assertSame(Passwortregel::HINWEIS, $json['Message'], $passwort);
            $this->assertNull(Member::get()->filter('Email', $email)->first(), "$passwort: kein Konto angelegt");
        }
    }

    public function testPasswortNachRegelLegtKontoAn(): void
    {
        // Genau das Passwort, an dem die Registrierung am 2026-11-27 auf dev und live scheiterte
        $json = $this->registrieren('erna@test.example', 'Worldscr8tcher');
        $this->assertSame('good', $json['Status']);
        $member = Member::get()->filter('Email', 'erna@test.example')->first();
        $this->assertNotNull($member, 'Konto angelegt');
        $this->assertContains('privatkunden', $member->Groups()->column('Code'), 'in der Standard-Kundengruppe');
    }

    public function testUngleichePasswoerterBleibenEineMeldung(): void
    {
        $json = $this->registrieren('ungleich@test.example', 'Worldscr8tcher', 'Worldscr8tcheR');
        $this->assertSame('error', $json['Status']);
        $this->assertNull(Member::get()->filter('Email', 'ungleich@test.example')->first());
    }
}
