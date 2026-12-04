<?php
declare(strict_types=1);
namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\Schema\SchemaMigrator;
use TYPO3\CMS\Core\Database\Schema\SqlReader;

/** Prints what the Install Tool "Analyze database" would suggest (add/change and remove sections). */
#[AsCommand('wscommerce:schema:check', 'Shows what the database analyzer would change (dev tool), optionally applies matching ADD/CHANGE statements')]
final class SchemaCheckCommand extends Command
{
    public function __construct(private readonly SqlReader $sqlReader, private readonly SchemaMigrator $schemaMigrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_REQUIRED, 'Apply only ADD/CHANGE statements containing this substring');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $statements = $this->sqlReader->getCreateTableStatementArray($this->sqlReader->getTablesDefinitionString());
        if ($filter = (string)$input->getOption('apply')) {
            $selected = [];
            foreach ($this->schemaMigrator->getUpdateSuggestions($statements) as $sections) {
                foreach (['create_table', 'add', 'change'] as $section) {
                    foreach ($sections[$section] ?? [] as $hash => $sql) {
                        if (str_contains($sql, $filter)) {
                            $selected[$hash] = $sql;
                        }
                    }
                }
            }
            $result = $this->schemaMigrator->migrate($statements, $selected);
            $output->writeln(sprintf('applied %d statements, errors: %s', count($selected), json_encode($result)));
            return Command::SUCCESS;
        }
        foreach ([false => 'ADD/CHANGE', true => 'REMOVE'] as $remove => $label) {
            $all = $this->schemaMigrator->getUpdateSuggestions($statements, (bool)$remove);
            foreach ($all as $connection => $sections) {
                foreach ($sections as $section => $sqls) {
                    if ($section === 'tables_count' || !is_array($sqls)) {
                        continue;
                    }
                    foreach ($sqls as $sql) {
                        $output->writeln(sprintf('[%s/%s] %s', $label, $section, $sql));
                    }
                }
            }
        }
        $output->writeln('-- done');
        return Command::SUCCESS;
    }
}
