<?php

declare(strict_types=1);

namespace WebwirkungPropertyMerger\Command\Property\Group\Option;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WebwirkungPropertyMerger\Service\Product\Product;
use WebwirkungPropertyMerger\Service\Property\Group;
use WebwirkungPropertyMerger\Service\Property\Option;

#[AsCommand(name: 'webwirkung:property-merge', description: 'Merge your properties fields easily.')]
class Merge extends Command
{
    public function __construct(
        private readonly Group $propertyGroupService,
        private readonly Option $propertyGroupOptionService,
        private readonly Product $productService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
              ->addOption('source', 's', InputOption::VALUE_REQUIRED, 'origin/source - Which options do you merge?')
              ->addOption('destination', 'd', InputOption::VALUE_REQUIRED, 'Destination of the merge action')
              ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dry run without modifying the database.')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $source = $input->getOption('source');
        $destination = $input->getOption('destination');
        $dryRun = $input->getOption('dry-run');

        if (!$source || !Uuid::isValid($source)) {
            $output->writeln('<error> The source ID is not valid. </error>');

            return Command::FAILURE;
        }

        if (!$destination || !Uuid::isValid($destination)) {
            $output->writeln('<error> The destination ID is not valid. </error>');

            return Command::FAILURE;
        }

        $propertyGroups = $this->propertyGroupService->getByIds([$source, $destination]);

        if (count($propertyGroups) === 0) {
            $output->writeln('<bg=yellow> You don\'t have defined property groups. </>');

            return Command::SUCCESS;
        }

        if (count($propertyGroups) === 1) {
            $output->writeln(sprintf(
                '<bg=yellow> The %s group not found. </>',
                array_key_exists($source, $propertyGroups) ? 'destination' : 'source'
            ));

            return Command::SUCCESS;
        }

        $sourceGroupOptions = $propertyGroups[$source]->getOptions()->getElements();
        $destinationGroupOptions = $propertyGroups[$destination]->getOptions()->getElements();

        $table = new Table($output);
        $table->setHeaders(['Property ID', 'Property name', 'Action']);

        $x = 0;
        foreach ($sourceGroupOptions as $option) {
            $inDestination = array_filter($destinationGroupOptions, fn ($item) => trim((string) $item->getName()) === trim((string) $option->getName()));

            if (!empty($inDestination)) {
                if (!$dryRun) {
                    $products = $this->productService->findByGroupOption($option->getId());
                    $inDestination = reset($inDestination);

                    /** @var ProductCollection $productCollection */
                    $productCollection = $products->getEntities();
                    foreach ($productCollection as $product) {
                        $changedPropertyIds = array_map(fn ($item) => $item === $option->getId() ? ['id' => $inDestination->getId()] : ['id' => $item], $product->getPropertyIds() ?? []);
                        $this->productService->updateProperty($product->getId(), $option->getId(), array_unique($changedPropertyIds, SORT_REGULAR));
                    }

                    $productWithOptions = $this->productService->findOptions($option->getId());

                    /** @var ProductCollection $productOptionCollection */
                    $productOptionCollection = $productWithOptions->getEntities();
                    foreach ($productOptionCollection as $productOption) {
                        $this->productService->updateOptions($productOption->getId(), $option->getId(), $inDestination);
                    }

                    $productConfigurations = $this->productService->findConfiguration($option->getId());

                    /** @var ProductCollection $productConfigurationCollection */
                    $productConfigurationCollection = $productConfigurations->getEntities();
                    foreach ($productConfigurationCollection as $productConfiguration) {
                        $configration = array_filter($productConfiguration->getConfiguratorSettings()?->getElements() ?? [], fn ($item) => $item->getOptionId() === $option->getId());
                        $this->productService->updateConfigurator($productConfiguration->getId(), $inDestination, reset($configration));
                    }

                    $this->propertyGroupOptionService->delete($option->getId());
                }

                $table->setRow($x++, [$option->getId(), $option->getName(), 'Overriden']);
                continue;
            }

            if (!$dryRun) {
                $this->propertyGroupOptionService->update($destination, $option->getId());
            }
            $table->setRow($x++, [$option->getId(), $option->getName(), 'Merged']);
        }

        if (!$dryRun) {
            $this->propertyGroupService->delete($source);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
