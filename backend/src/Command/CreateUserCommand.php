<?php

declare(strict_types=1);

namespace App\Command;

use App\Dto\RegisterRequest;
use App\Entity\User;
use App\Exception\EmailAlreadyRegisteredException;
use App\Service\UserRegistrationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * How accounts are made on a closed instance (REGISTRATION_ENABLED=0). Same
 * rules as the registration route: the request is checked by the same
 * object, and the account made by the same service.
 */
#[AsCommand(
    name: 'app:user:create',
    description: 'Creates an account, asking for its password; with --admin, an administrator.',
)]
final class CreateUserCommand
{
    public function __construct(
        private readonly UserRegistrationService $userRegistrationService,
        private readonly ValidatorInterface $validator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'E-mail address of the account')]
        string $email,
        #[Option(description: 'Make the account an administrator')]
        bool $admin = false,
    ): int {
        // Asked rather than passed as an argument: a password on the command
        // line would stay in the shell history and in the process list.
        $password = $io->askHidden('Password (10 characters or more)');
        if (null === $password) {
            $io->error('A password is needed: run the command in an interactive terminal.');

            return Command::FAILURE;
        }
        if ($io->askHidden('The same password again') !== $password) {
            $io->error('The two passwords differ.');

            return Command::FAILURE;
        }

        $request = new RegisterRequest($email, $password);
        $violations = $this->validator->validate($request);
        if (\count($violations) > 0) {
            foreach ($violations as $violation) {
                $io->error(sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage()));
            }

            return Command::FAILURE;
        }

        try {
            $user = $this->userRegistrationService->register($request->email, $request->password);
        } catch (EmailAlreadyRegisteredException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ($admin) {
            $user->setRoles([User::ROLE_ADMIN]);
            $this->entityManager->flush();
        }

        $io->success(sprintf($admin ? 'Administrator %s created.' : 'Account %s created.', $user->getEmail()));

        return Command::SUCCESS;
    }
}
