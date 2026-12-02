<?php

declare(strict_types=1);

namespace Zara\Core\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zara\Auth\Hash\NativePasswordHasher;
use Zara\Studio\Http\StudioCredential;

/**
 * Produces legacy environment entries for Studio installations that do not
 * use the first-run account form. The hash — never the password — is printed
 * and verified by the same hasher the browser uses.
 *
 * Registered in a development environment only.
 */
#[AsCommand(name: 'studio:hash-password', description: 'Génère les variables d’environnement Studio (compatibilité)')]
final class StudioHashPasswordCommand extends Command
{
    private readonly NativePasswordHasher $hasher;

    public function __construct()
    {
        parent::__construct();
        $this->hasher = new NativePasswordHasher();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $username = trim((string) $io->ask('Utilisateur Studio'));
        $password = (string) $io->askHidden('Mot de passe Studio (saisie masquée)');
        // The prompt echoes nothing, so a mistyped character is invisible and
        // the only symptom is a refused login days later.
        if ($password !== (string) $io->askHidden('Confirmez le mot de passe')) {
            $io->error('Les deux saisies ne correspondent pas : rien n’a été généré.');

            return Command::FAILURE;
        }

        if ($username === '' || $password === '') {
            $io->error('Un utilisateur et un mot de passe sont nécessaires : sans les deux, Studio reste fermé.');

            return Command::FAILURE;
        }

        try {
            $hash = $this->hasher->hash($password);
        } catch (\Throwable $e) {
            $io->error('Le mot de passe ne peut pas être haché : ' . $e->getMessage());

            return Command::FAILURE;
        }

        if (!$this->hasher->verify($password, $hash)) {
            // Unreachable unless the hasher and the check disagree; say so here
            // rather than leaving the developer to discover it through the form.
            $io->error('Le hash produit ne vérifie pas ce mot de passe. Ne l’utilisez pas.');

            return Command::FAILURE;
        }

        // Single quotes: a bcrypt hash is full of '$', which dotenv would
        // otherwise try to expand.
        $io->success('Placez ces deux lignes dans .env, puis rechargez le serveur :');
        $io->writeln(sprintf("%s='%s'", StudioCredential::USER_VAR, $username));
        $io->writeln(sprintf("%s='%s'", StudioCredential::HASH_VAR, $hash));
        $io->writeln(sprintf(
            '<comment>À la connexion : « %s » et le mot de passe tel que vous l’avez tapé — jamais la valeur de %s.</comment>',
            $username,
            StudioCredential::HASH_VAR
        ));

        return Command::SUCCESS;
    }
}
