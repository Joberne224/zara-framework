<?php

declare(strict_types=1);

namespace Zara\Core\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zara\Studio\Http\StudioCredential;

/**
 * Tests a Studio username/password against the configured file or legacy
 * environment credentials. The browser answer stays deliberately generic —
 * this is the dev-side counterpart, where naming the failing half is the point.
 *
 * Registered in a development environment only.
 */
#[AsCommand(name: 'studio:check-credential', description: 'Contrôle les identifiants Studio configurés')]
final class StudioCheckCredentialCommand extends Command
{
    public function __construct(private readonly string $projectRoot)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $credential = new StudioCredential($this->projectRoot);
        $configuredUsers = array_column($credential->accounts(), 'username');

        $io->definitionList(
            ['Utilisateurs Studio' => json_encode($configuredUsers, JSON_UNESCAPED_UNICODE)],
            ['Hash du mot de passe' => $credential->hashDescription()],
        );

        if (!$credential->isConfigured()) {
            $io->error('Aucun identifiant Studio configuré : ouvrez /studio pour créer le premier compte.');

            return Command::FAILURE;
        }

        $username = (string) $io->ask('Utilisateur à tester');
        $password = (string) $io->askHidden('Mot de passe à tester (saisie masquée)');

        if ($credential->verify($username, $password)) {
            $io->success('Ce couple ouvre Studio : le navigateur refuse donc autre chose que ce que vous croyez taper.');

            return Command::SUCCESS;
        }

        $userMatches = $username !== '' && in_array($username, $configuredUsers, true);

        if (!$userMatches) {
            $io->error(sprintf(
                'Utilisateur refusé : comptes configurés %s, soumis %s. La comparaison est sensible à la casse, et l’espace final n’est pas retiré.',
                json_encode($configuredUsers, JSON_UNESCAPED_UNICODE),
                json_encode($username, JSON_UNESCAPED_UNICODE)
            ));
        } else {
            $io->error(strlen($password) > 72
                ? 'bcrypt ne hache que les 72 premiers octets : le mot de passe a pu être saisi tronqué à un moment et entier à un autre.'
                : 'Ce mot de passe ne correspond pas au hash stocké.');
        }

        $io->comment('Les identifiants sont lus dans storage/credentials.php, ou depuis STUDIO_USER / STUDIO_PASSWORD_HASH si ces deux variables sont définies.');

        return Command::FAILURE;
    }
}
