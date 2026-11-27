<?php

namespace Schrattenholz\OrderProfileFeature\Tests;

use Schrattenholz\OrderProfileFeature\OrderCustomerGroup;
use Schrattenholz\OrderProfileFeature\Passwortregel;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Member;
use SilverStripe\Security\Validation\PasswordValidator;

/**
 * Regressionstest: Registrierung ueber den Dialog (registerMember).
 *
 * 1. Bis 2026-11-27 lehnte die SS6-Vorgabe (EntropyPasswordValidator) Passwoerter wie
 *    "Worldscr8tcher" ab; write() warf eine ValidationException -- 500 ohne Meldung
 *    (live 18x seit 2026-11-21). Jetzt: feste Regel aus _config/passwords.yml.
 * 2. Mit Bestaetigungsmail (der Dialog schickt immer sec mit) meldete der Shop "Bitte
 *    versuche es erneut", obwohl Konto und Mail da waren: Email::send() gibt unter SS6
 *    nichts zurueck. Und der Wiederverkaeufer-Hinweis kam in diesem Zweig nie an.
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

    private function registrieren(string $email, string $passwort, array $optionen = []): array
    {
        $gruppe = $optionen['gruppe'] ?? 'privat';
        $person = [
            'CreateUserAccountCustomerGroup' => (string)$this->idFromFixture(OrderCustomerGroup::class, $gruppe),
            'Company' => '', 'Gender' => 'Frau', 'FirstName' => 'Erna', 'Surname' => 'Test',
            'PhoneNumber' => '0000', 'Email' => $email, 'ZIP' => '55444', 'City' => 'Dörrebach',
            'Street' => 'Teststraße 1',
            'CreateUserAccountPassword' => $passwort,
            'CreateUserAccountPasswordConfirm' => $optionen['wiederholung'] ?? $passwort,
            'privacypolicy' => 'on',
        ];
        // Der Dialog schickt immer "&sec=13" mit: Konto mit Double-Opt-In und Bestaetigungsmail
        $url = 'home/registerMember?person=' . rawurlencode(json_encode($person)) . (($optionen['bestaetigung'] ?? false) ? '&sec=13' : '');
        $antwort = $this->get($url);
        $this->assertSame(200, $antwort->getStatusCode(), "Registrierung mit '$passwort': kein Serverfehler");
        $json = json_decode((string)$antwort->getBody(), true);
        $this->assertIsArray($json, 'JSON-Antwort');
        return $json;
    }

    public function testDieKonfigurierteRegelIstAktiv(): void
    {
        $this->assertNotNull(Member::password_validator(), 'im Test ist ein Passwortpruefer gesetzt');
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

    public function testMitBestaetigungsmailMeldetErfolgUndVerschicktMail(): void
    {
        $json = $this->registrieren('optin@test.example', 'Worldscr8tcher', ['bestaetigung' => true]);
        $this->assertSame('good', $json['Status'], 'kein falsches "Bitte versuche es erneut"');
        $this->assertStringContainsString('E-Mail', $json['Message']);
        $this->assertNotNull(Member::get()->filter('Email', 'optin@test.example')->first(), 'Konto angelegt');
        $this->assertEmailSent('optin@test.example');
    }

    public function testWiederverkaeuferBekommtDenHinweis(): void
    {
        $json = $this->registrieren('haendler@test.example', 'Worldscr8tcher', ['bestaetigung' => true, 'gruppe' => 'haendler']);
        $this->assertSame('info', $json['Status']);
        $this->assertStringContainsString('E-Mail', $json['Message'], 'Bestaetigung per Mail');
        $this->assertStringContainsString('vorerst als Privatkunde angelegt', $json['Message'], 'Wiederverkaeufer-Hinweis');
    }

    public function testVorhandeneAdresseGibtVerstaendlicheMeldung(): void
    {
        $this->registrieren('doppelt@test.example', 'Worldscr8tcher');
        $json = $this->registrieren('doppelt@test.example', 'Worldscr8tcher', ['bestaetigung' => true]);
        $this->assertSame('error', $json['Status']);
        $this->assertStringContainsString('existiert bereits', $json['Message']);
    }

    public function testUngleichePasswoerterBleibenEineMeldung(): void
    {
        $json = $this->registrieren('ungleich@test.example', 'Worldscr8tcher', ['wiederholung' => 'Worldscr8tcheR']);
        $this->assertSame('error', $json['Status']);
        $this->assertNull(Member::get()->filter('Email', 'ungleich@test.example')->first());
    }
}
