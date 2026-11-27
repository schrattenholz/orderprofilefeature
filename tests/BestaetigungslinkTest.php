<?php

namespace Schrattenholz\OrderProfileFeature\Tests;

use Schrattenholz\OrderProfileFeature\Bestaetigungslink;
use Schrattenholz\OrderProfileFeature\OrderCustomerGroup;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Member;

/**
 * Sicherheits-Regressionstest: Links in Bestaetigungsmails (2026-11-27).
 *
 * Vorher reichte die Mitgliedsnummer: doubleoptin/confirm|deny/<ID> bestaetigte oder LOESCHTE
 * fremde, unbestaetigte Konten; groupconfirmation/confirm/<ID> gab jedem, der seine eigene Nummer
 * kannte (sie steht im Link der eigenen Bestaetigungsmail), den Wiederverkaeufer-Status.
 * Jetzt wirkt ein Link nur mit dem Pruefschluessel aus der Mail.
 */
class BestaetigungslinkTest extends FunctionalTest
{
    protected static $fixture_file = 'BestaetigungslinkTest.yml';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (SiteTree::get() as $seite) {
            $seite->publishSingle();
        }
    }

    private function konto(string $name): Member
    {
        return Member::get()->byID($this->idFromFixture(Member::class, $name));
    }

    private function gruppen(Member $m): array
    {
        return Member::get()->byID($m->ID)->Groups()->column('Code');
    }

    public function testKundenlinkOhneOderMitFalschemSchluesselBestaetigtNicht(): void
    {
        $m = $this->konto('neukunde');
        foreach (["doubleoptin/confirm/{$m->ID}", "doubleoptin/confirm/{$m->ID}/" . str_repeat('0', 32)] as $url) {
            $antwort = $this->get($url);
            $this->assertSame(200, $antwort->getStatusCode(), $url);
            $this->assertStringContainsString('nicht gültig', (string)$antwort->getBody(), $url);
            $this->assertSame(0, (int)Member::get()->byID($m->ID)->DoubleOptIn, "$url: nicht bestaetigt");
        }
    }

    public function testKundenlinkOhneSchluesselLoeschtNicht(): void
    {
        $m = $this->konto('neukunde');
        $this->get("doubleoptin/deny/{$m->ID}");
        $this->assertNotNull(Member::get()->byID($m->ID), 'Konto noch da');
    }

    public function testKundenlinkMitSchluesselBestaetigt(): void
    {
        $m = $this->konto('neukunde');
        $schluessel = Bestaetigungslink::schluessel($m, Bestaetigungslink::KUNDE);
        $antwort = $this->get("doubleoptin/confirm/{$m->ID}/$schluessel");
        $this->assertSame(200, $antwort->getStatusCode());
        $nachher = Member::get()->byID($m->ID);
        $this->assertSame(1, (int)$nachher->DoubleOptIn, 'bestaetigt');
        $this->assertSame(0, (int)$nachher->NeedsDoubleOptIn);
    }

    public function testSchluesselGiltNurFuerSeinenZweck(): void
    {
        $m = $this->konto('haendler');
        // Ein Kunden-Schluessel darf keine Gruppe freischalten
        $falscherZweck = Bestaetigungslink::schluessel($m, Bestaetigungslink::KUNDE);
        $this->get("groupconfirmation/confirm/{$m->ID}/$falscherZweck");
        $this->assertNotContains('wiederverkaeufer', $this->gruppen($m));
    }

    public function testGruppenlinkOhneSchluesselSchaltetNichtFrei(): void
    {
        $m = $this->konto('haendler');
        $antwort = $this->get("groupconfirmation/confirm/{$m->ID}");
        $this->assertSame(200, $antwort->getStatusCode());
        $this->assertNotContains('wiederverkaeufer', $this->gruppen($m), 'kein Wiederverkaeufer-Status ohne Schluessel');
        $this->assertSame(
            $this->idFromFixture(\SilverStripe\Security\Group::class, 'wiederverkaeufer'),
            (int)Member::get()->byID($m->ID)->RequestedGroupID,
            'Anfrage bleibt offen'
        );
    }

    public function testGruppenlinkMitSchluesselSchaltetFrei(): void
    {
        $m = $this->konto('haendler');
        $schluessel = Bestaetigungslink::schluessel($m, Bestaetigungslink::GRUPPE);
        $this->get("groupconfirmation/confirm/{$m->ID}/$schluessel");
        $this->assertContains('wiederverkaeufer', $this->gruppen($m));
        $this->assertNotContains('privatkunden', $this->gruppen($m));
    }

    public function testRegistrierungsmailEnthaeltLinkMitSchluessel(): void
    {
        $person = [
            'CreateUserAccountCustomerGroup' => (string)$this->idFromFixture(OrderCustomerGroup::class, 'privat'),
            'Company' => '', 'Gender' => 'Frau', 'FirstName' => 'Mia', 'Surname' => 'Mail',
            'PhoneNumber' => '0000', 'Email' => 'mail@test.example', 'ZIP' => '55444', 'City' => 'Dörrebach',
            'Street' => 'Teststraße 1', 'CreateUserAccountPassword' => 'Worldscr8tcher',
            'CreateUserAccountPasswordConfirm' => 'Worldscr8tcher', 'privacypolicy' => 'on',
        ];
        $this->get('home/registerMember?person=' . rawurlencode(json_encode($person)) . '&sec=13');
        $m = Member::get()->filter('Email', 'mail@test.example')->first();
        $this->assertNotNull($m, 'Konto angelegt');
        $mail = $this->findEmail('mail@test.example');
        $this->assertNotNull($mail, 'Bestaetigungsmail verschickt');
        $inhalt = implode(' ', array_filter($mail, 'is_string'));
        $erwartet = "doubleoptin/confirm/{$m->ID}/" . Bestaetigungslink::schluessel($m, Bestaetigungslink::KUNDE);
        $this->assertStringContainsString($erwartet, $inhalt, 'Link in der Mail traegt den Schluessel');
    }
}
