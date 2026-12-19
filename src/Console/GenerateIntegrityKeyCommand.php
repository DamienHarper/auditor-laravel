<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Integrity\KeyPair;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:integrity:keygen, as the Doctrine provider's GenerateIntegrityKeyCommand.
 */
final class GenerateIntegrityKeyCommand extends Command
{
    protected $signature = 'audit:integrity:keygen';

    protected $description = 'Generate an Ed25519 key pair to sign the integrity checkpoints.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command prints a new key pair (it writes nothing): put the signing key
        in AUDITOR_INTEGRITY_SIGNING_KEY, and give the verify key to whoever verifies the audit tables. When
        you replace the signing key, add the verify key of the former one to "auditor.integrity.verify_keys",
        so that the checkpoints it signed stay valid.
        HELP;

    public function handle(): int
    {
        try {
            $keyPair = KeyPair::generate();
        } catch (\LogicException $logicException) {
            $this->error($logicException->getMessage());

            return self::FAILURE;
        }

        $this->output->writeln([
            'Signing key (secret: keep it out of the database, e.g. in AUDITOR_INTEGRITY_SIGNING_KEY):',
            $keyPair->secretKey,
            '',
            'Verify key (public: give it to whoever verifies the audit tables):',
            $keyPair->publicKey,
            '',
            \sprintf('Key id: %s', KeyPair::keyId($keyPair->publicKey)),
        ], OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
