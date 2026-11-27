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

class OrderProfileFeature_GroupConfirmation_Controller extends PageController{
	 private static $allowed_actions = array (
		'edit'
	);
	 private static $url_handlers = array(        
	 	'' => 'GroupConfirmation',
        '$Action/$ClientID/$Schluessel' => 'edit'
    );
	public function edit() {
			$member=Member::get()->byID($this->getRequest()->param('ClientID'));
			$doc=new ArrayData
			(
				array(
					'Content'=>"test",'Client'=>$member
				)
			);
			$client=Member::get()->byID($this->getRequest()->param('ClientID'));
			$defaultCostumerGroup=OrderCustomerGroup::get()->filter('IsDefault',true)->First();
			if(!Bestaetigungslink::gueltig($client, Bestaetigungslink::GRUPPE, $this->getRequest()->param('Schluessel'))){
				// Ohne gueltigen Pruefschluessel nichts aendern -- sonst konnte sich jeder Kunde mit seiner
				// eigenen Nummer selbst zum Wiederverkaeufer machen
				$doc->Content="Dieser Link ist nicht gültig. Bitte verwende den Link aus der E-Mail oder setze die Kundengruppe im CMS.";
			}else if($client->RequestedGroupID>0){
				if($this->getRequest()->param('Action')=='confirm'){
					$client->Groups()->add(Group::get()->byID($client->RequestedGroupID));
					$client->Groups()->remove(Group::get()->byID($defaultCostumerGroup->GroupID));
					$doc->Content="Sie haben den Status des Kunden als Wiederverkäufer bestätigt.<br/>Er wird per E-Mail informiert.";
					$message="confirmed";
				}else if($this->getRequest()->param('Action')=='deny'){					
					$doc->Content="Der Kunde wird weiterhin als Privatkunde geführt. Er wird per E-Mail informiert.";
					$message="denied";
				}
				$this->sendGroupConfirmation($client,$message);
				$client->RequestedGroupID=0;
				$client->write();
			}else{
				$doc->Content="Die Überprüfung ist bereits abgeschlossen.";
			}
			
			return $doc->renderWith('Schrattenholz\\OrderProfileFeature\\Layout\\GroupConfirmation'); 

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