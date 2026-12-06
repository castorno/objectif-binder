<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The catalog is for signed-in users only. Tests about what it answers, not
 * about who may ask, sign in once: every request of the client then carries
 * the token of a throwaway user, rolled back with the test.
 */
trait SignsInAReader
{
    /** For one request, to see what a visitor gets: no token sent. */
    private const array AS_A_VISITOR = ['HTTP_AUTHORIZATION' => ''];

    private function signInAReader(KernelBrowser $client, EntityManagerInterface $em): User
    {
        $reader = new User('reader-'.uniqid().'@example.com')->setPassword('not-a-real-hash');
        $em->persist($reader);
        $em->flush();

        $token = static::getContainer()->get(JWTTokenManagerInterface::class)->create($reader);
        $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);

        return $reader;
    }
}
