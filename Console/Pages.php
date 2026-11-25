<?php

namespace InSpace\Nova\Console;

use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Pages extends Command
{
    public function __construct(private readonly CollectionFactory $pages)
    {
        parent::__construct('nova:pages');
    }

    protected function configure(): void
    {
        $this->setDescription('List CMS pages with their identifiers and assigned store views.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach ($this->pages->create() as $page) {
            $output->writeln(json_encode([
                'page_id' => (int) $page->getId(),
                'identifier' => $page->getIdentifier(),
                'title' => $page->getTitle(),
                'store_ids' => array_map('intval', (array) $page->getStoreId()),
            ], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        }
        return Command::SUCCESS;
    }
}
