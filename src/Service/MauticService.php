<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;

use ControleOnline\Library\Utils\Mautic\Prospect;
use ControleOnline\Library\Utils\Mautic\Client\Contacts;
use ControleOnline\Library\Utils\Mautic\Model\Company;
use ControleOnline\Library\Utils\Mautic\Model\Contact;

use ControleOnline\Entity\People as Provider;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Entity\Config;

class MauticService
{

  private $em      = null;

  private $clients = [];

  public function __construct(EntityManagerInterface $entityManager)
  {
    $this->em = $entityManager;
  }

  public function getProspect(array $data, int $providerId): Prospect
  {
    $provider = $this->em->find(Provider::class, $providerId);
    $configs  = $this->getClientData($provider);

    // configure client

    $contacts = new Contacts($configs['endpoint']);

    $contacts->setAuth($configs['username'], $configs['password']);

    // configure data

    $company  = new Company();
    $contact  = new Contact();

    $company->setAlias($provider->getAlias());
    $company->setName ($provider->getName ());

    $contact
      ->setEmail($data['email'])
      ->setName ($data['name' ])
      ->setPhone($data['phone'])
      ->setTags ([
        'prospect',
        'quote'   ,
      ]);

    $contact->addTag('quote-' . strtolower($data['ufOrigin']));

    return (new Prospect($contacts))->setCompany($company)->setContact($contact);
  }

  private function getClientData(Provider $provider): array
  {
    $providerId = $provider->getId();

    if (isset($this->clients[$providerId]))
      return $this->clients[$providerId];

    // Mautic credentials are the company's "mautic" config context (app-community#1800);
    // the repository still falls back to the legacy "mautic-" key prefix.
    $configs = $this->em->getRepository(Config::class)->getMauticConfigByPeople($provider);
    if (empty($configs))
      throw new \Exception(
        sprintf('Company config data for "%s" was not found', $provider->getName())
      );

    $username = $configs['mautic-basic-auth-user'] ?? null;
    $password = $configs['mautic-basic-auth-password'] ?? null;
    $endpoint = $configs['mautic-url'] ?? null;

    if ($username === null)
      throw new \Exception('Mautic client username config not found');

    if ($password === null)
      throw new \Exception('Mautic client password config not found');

    if ($endpoint === null)
      throw new \Exception('Mautic client endpoint config not found');

    return $this->clients[$providerId] = ['username' => $username, 'password' => $password, 'endpoint' => $endpoint];
  }
}
