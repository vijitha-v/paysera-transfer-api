<?php
declare(strict_types=1);

namespace App\Tests;

use App\Entity\Account;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Base class for integration tests that hit the real test database.
 *
 * Each test gets a pristine schema: we drop all tables and recreate them from
 * entity metadata in setUp(). Slower than truncation but guaranteed clean,
 * and we don't have to reason about test-ordering side effects.
 */
abstract class DatabaseTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->em);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

 protected function tearDown(): void
{
    parent::tearDown();
    if (isset($this->em)) {
        $this->em->clear();
    }
}

    protected function createAccount(string $owner, string $currency, string $balanceMinor): Account
    {
        $account = new Account($owner, $currency, $balanceMinor);
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}