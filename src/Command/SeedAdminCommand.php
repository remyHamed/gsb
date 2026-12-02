<?php

namespace App\Command;

use App\Entity\Account;
use App\Repository\Impl\AccountRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:seed-admin',
    description: 'Crée ou promeut le compte administrateur initial depuis ADMIN_EMAIL et ADMIN_PASSWORD.'
)]
final class SeedAdminCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accountRepository,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = $_ENV['ADMIN_EMAIL'] ?? getenv('ADMIN_EMAIL') ?: null;
        $password = $_ENV['ADMIN_PASSWORD'] ?? getenv('ADMIN_PASSWORD') ?: null;

        if (!$email || !$password) {
            $output->writeln('<comment>ADMIN_EMAIL ou ADMIN_PASSWORD non défini : seed ignoré.</comment>');
            return Command::SUCCESS;
        }

        $account = $this->accountRepository->findOneBy(['email' => $email]);

        if ($account) {
            $account->setRoles(['ADMIN', 'MANAGER']);
            $account->setIsActive(true);
            $this->em->flush();

            $output->writeln(sprintf('<info>Compte existant %s promu en ADMIN / MANAGER.</info>', $email));
            return Command::SUCCESS;
        }

        $admin = new Account();
        $admin->setEmail($email);
        $admin->setPasswordHash($this->passwordHasher->hashPassword($admin, $password));
        $admin->setRoles(['ADMIN', 'MANAGER']);
        $admin->setIsActive(true);

        $this->em->persist($admin);
        $this->em->flush();

        $output->writeln(sprintf('<info>Compte admin %s créé avec succès.</info>', $email));
        return Command::SUCCESS;
    }
}