<?php

namespace Schrattenholz\OrderProfileFeature;

use PageController;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Model\ArrayData;
use SilverStripe\Control\Email\Email;
use Schrattenholz\Order\OrderConfig;

use SilverStripe\Core\Injector\Injector;
use Psr\Log\LoggerInterface;

class OrderProfileFeature_DoubleOptIn_Controller extends PageController{
	 private static $allowed_actions = array (
		'edit'
	);
	 private static $url_handlers = array(        
	 	'' => 'DoubleOptIn',
        '$Action/$ClientID/$Schluessel' => 'edit'
    );
	public function edit() {
			$member=Member::get()->byID($this->getRequest()->param('ClientID'));
			$doc=new ArrayData
			(
				array(
					'Content'=>"test",'Client'=>$member,'Title'=>'Registrierung bestätigen'
				)
			);
			$client=Member::get()->byID($this->getRequest()->param('ClientID'));
			if(!Bestaetigungslink::gueltig($client, Bestaetigungslink::KUNDE, $this->getRequest()->param('Schluessel'))){
				// Kein Konto zu dieser Nummer, oder der Pruefschluessel fehlt/stimmt nicht (frueher reichte
				// die Nummer -- fremde Konten liessen sich so bestaetigen oder loeschen)
				$doc->Content="Dieser Bestätigungslink ist nicht gültig. Bitte verwende den Link aus der E-Mail oder registriere dich erneut.";
			}else if($client->NeedsDoubleOptIn){
				if($this->getRequest()->param('Action')=='confirm'){
					$client->DoubleOptIn=true;
					$doc->Content="Deine Registrieung ist nun abgeschlossen. ";
					$defaultCostumerGroup=OrderCustomerGroup::get()->filter('IsDefault',true)->First();
					Injector::inst()->get(LoggerInterface::class)->error("defaultCostumerGroup->ID=".$defaultCostumerGroup->ID."client->RequestedGroupID=".$client->RequestedGroupID);
					if($defaultCostumerGroup->GroupID!=$client->RequestedGroupID){
						
						$doc->Content.="Da du dich als ".$client->RequestedGroup->Title." angemeldet hast, prüfen wir nun deine Gruppenzugehörigkeit und benachrichtigen dich dann umgehend per E-Mail. Bis dahin wirst Du im Shop als ".$defaultCostumerGroup->Group()->Title." behandelt. Natürlich werden wir die Preise auf der entgültigen Rechnung entsprechend deiner tatsächlichen Gruppenzugehörikeit anpassen.";
						$this->sendGroupRequestToAdmin($client);
					}
					$client->NeedsDoubleOptIn=false;
					$message="confirmed";
				}else if($this->getRequest()->param('Action')=='deny'){
					$client->delete();
					$doc->Content="Die Registrierung wurde abgebrochen und Deine E-Mai-Adresse aus unserer Datenbank gelöscht.";
					$message="denied";
				}
				$client->write();
			}else{
				$doc->Content="Die Registrierung ist bereits abgeschlossen.";
			}
			
			// Im Kontext des Controllers rendern: nur so stehen $OrderConfig (Logo im Kopf), Menue
			// und Links zur Verfuegung. Ein loses ArrayData kannte sie nicht -- das Logo blieb leer.
			return $this->customise($doc)->renderWith('Schrattenholz\\OrderProfileFeature\\DoubleOptIn');

	}
	public function sendGroupConfirmation($client,$message)
	{
		
		if($message=="confirmed"){
			$subject="Kundenkonto";
		}else{
			$subject="Kundenkonto";
		}
		$email = Email::create()
			->setHTMLTemplate('Schrattenholz\\OrderProfileFeature\\Layout\\Email_GroupConfirmationToClient') 
			->setData([
				//'BaseHref' => $_SERVER['DOCUMENT_ROOT'],
				'CheckoutAddress' =>$client,
				'OrderConfig'=>OrderConfig::get()->First(),
				'Message'=>$message
				
			])
			->setFrom(OrderConfig::get()->First()->InfoEmail)
			->setTo($client->Email)
			->setSubject($subject);
		// SS6: Email::send() gibt nichts zurueck (void) und wirft bei einem Fehler. Frueher stand
		// hier if($email->send()) -- immer falsch: die Registrierung meldete "Bitte versuche es
		// erneut", obwohl Konto und Mail da waren (dev 2026-11-27).
		try{
			$email->send();
			return true;
		}catch(\Throwable $e){
			\SilverStripe\Core\Injector\Injector::inst()->get(\Psr\Log\LoggerInterface::class)->error('Mail nicht verschickt: '.$e->getMessage());
			return false;
		}
	}
}