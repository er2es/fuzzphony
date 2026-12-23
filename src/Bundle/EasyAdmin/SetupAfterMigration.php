<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Symfony\Component\Console\Event\ConsoleTerminateEvent;

/**
 * @internal A deployment that has migrated the database gets the indexes of its new admin lists with it: nobody has to remember a
 * command when a CRUD controller is added. A failure is printed, never the exit code of the migration.
 */
final readonly class SetupAfterMigration
{
    private const array COMMANDS = ['doctrine:migrations:migrate', 'doctrine:schema:create', 'doctrine:schema:update'];

    /** Options with which these commands change nothing. */
    private const array DRY = ['dry-run', 'dump-sql', 'write-sql'];

    public function __construct(private AdminIndexSetup $setup) {}

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        $input = $event->getInput();
        if ($event->getExitCode() !== 0 || !in_array($event->getCommand()?->getName(), self::COMMANDS, true)
            || array_any(self::DRY, static fn(string $option): bool => $input->hasOption($option) && !in_array($input->getOption($option), [false, null], true))) {
            return;
        }
        try {
            $lines = $this->setup->run();
        } catch (\Throwable $e) {
            $lines = [AdminIndexSetup::FAILED . $e->getMessage()];
        }
        foreach ($lines as $line) {
            $event->getOutput()->writeln('Fuzzphony, EasyAdmin search: ' . $line);
        }
    }
}
