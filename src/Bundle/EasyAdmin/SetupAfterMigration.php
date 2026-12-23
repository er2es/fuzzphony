<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * @internal A deployment that has migrated the database gets the indexes of its new admin lists with it: nobody has to remember a
 * command when a CRUD controller is added. A failure is printed, never the exit code of the migration, and with a limit the deployment never
 * waits long: an application that has been in use for years starts with its small tables, and a line names the command for the others.
 */
final readonly class SetupAfterMigration
{
    private const array COMMANDS = ['doctrine:migrations:migrate', 'doctrine:schema:create', 'doctrine:schema:update'];

    /** Options with which these commands change nothing. */
    private const array DRY = ['dry-run', 'dump-sql', 'write-sql'];

    /** @param int|null $rows so many rows are indexed at most (null = all): about ten seconds for 100,000 */
    public function __construct(private AdminIndexSetup $setup, private ?int $rows = null) {}

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        $input = $event->getInput();
        if ($event->getExitCode() !== 0 || !in_array($event->getCommand()?->getName(), self::COMMANDS, true)
            || array_any(self::DRY, static fn(string $option): bool => $input->hasOption($option) && !in_array($input->getOption($option), [false, null], true))) {
            return;
        }
        $report = static fn(string $line) => $event->getOutput()->writeln('Fuzzphony, EasyAdmin search: ' . OutputFormatter::escape($line));
        try {
            $this->setup->run($this->rows, $report, remove: false);
        } catch (\Throwable $e) {
            $report(AdminIndexSetup::FAILED . $e->getMessage());
        }
    }
}
