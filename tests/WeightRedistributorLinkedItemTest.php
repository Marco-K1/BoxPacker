<?php

/**
 * Box packing (3D bin packing, knapsack problem).
 *
 * @author Doug Wright
 */
declare(strict_types=1);

namespace DVDoug\BoxPacker;

use DVDoug\BoxPacker\Test\LimitedSupplyTestBox;
use DVDoug\BoxPacker\Test\LinkedTestItem;
use DVDoug\BoxPacker\Test\TestBox;
use DVDoug\BoxPacker\Test\TestItem;
use PHPUnit\Framework\TestCase;

class WeightRedistributorLinkedItemTest extends TestCase
{
    /**
     * Ensure WeightRedistributor never splits a linked group across boxes.
     */
    public function testLinkedGroupIsNotSplitDuringWeightRedistribution(): void
    {
        $packer = new Packer();
        $packer->addBox(new TestBox('Box', 100, 100, 100, 0, 100, 100, 100, 50));

        $g1 = new LinkedTestItem('G1', 10, 10, 10, 15, Rotation::BestFit, 'group-A');
        $g2 = new LinkedTestItem('G2', 10, 10, 10, 15, Rotation::BestFit, 'group-A');
        $g3 = new LinkedTestItem('G3', 10, 10, 10, 15, Rotation::BestFit, 'group-A');
        $r1 = new TestItem('R1', 10, 10, 10, 5, Rotation::BestFit);
        $r2 = new TestItem('R2', 10, 10, 10, 5, Rotation::BestFit);
        $r3 = new TestItem('R3', 10, 10, 10, 5, Rotation::BestFit);

        $packer->addItem($g1);
        $packer->addItem($g2);
        $packer->addItem($g3);
        $packer->addItem($r1);
        $packer->addItem($r2);
        $packer->addItem($r3);

        $packedBoxes = $packer->pack();

        $packedItemObjects = [];
        foreach ($packedBoxes as $packedBox) {
            $boxHasGroupMember = false;
            $boxGroupMemberCount = 0;
            foreach ($packedBox->items as $packedItem) {
                $packedItemObjects[] = $packedItem->item;
                if ($packedItem->item instanceof LinkedTestItem) {
                    $boxHasGroupMember = true;
                    ++$boxGroupMemberCount;
                }
            }

            if ($boxHasGroupMember) {
                self::assertSame(3, $boxGroupMemberCount, 'All 3 members of group-A must be packed together in the same box, not split');
            }
        }

        self::assertCount(6, $packedItemObjects, 'No items should be lost during weight redistribution');
        self::assertContains($g1, $packedItemObjects);
        self::assertContains($g2, $packedItemObjects);
        self::assertContains($g3, $packedItemObjects);
        self::assertSame(0, $packer->getUnpackedItems()->count());
    }

    /**
     * Ensures that when multiple distinct linked groups are present, each group independently
     * stays intact (fully within a single box) during weight redistribution. Different groups
     * are allowed to end up in different boxes from each other - what must never happen is a
     * single group being split across more than one box.
     */
    public function testMultipleLinkedGroupsRemainIntactDuringWeightRedistribution(): void
    {
        $packer = new Packer();
        $packer->addBox(new TestBox('Box', 100, 100, 100, 0, 100, 100, 100, 60));

        $a1 = new LinkedTestItem('A1', 10, 10, 10, 25, Rotation::BestFit, 'group-A');
        $a2 = new LinkedTestItem('A2', 10, 10, 10, 25, Rotation::BestFit, 'group-A');
        $b1 = new LinkedTestItem('B1', 10, 10, 10, 5, Rotation::BestFit, 'group-B');
        $b2 = new LinkedTestItem('B2', 10, 10, 10, 5, Rotation::BestFit, 'group-B');
        $b3 = new LinkedTestItem('B3', 10, 10, 10, 5, Rotation::BestFit, 'group-B');
        $r1 = new TestItem('R1', 10, 10, 10, 10, Rotation::BestFit);
        $r2 = new TestItem('R2', 10, 10, 10, 10, Rotation::BestFit);

        $packer->addItem($a1);
        $packer->addItem($a2);
        $packer->addItem($b1);
        $packer->addItem($b2);
        $packer->addItem($b3);
        $packer->addItem($r1);
        $packer->addItem($r2);

        $packedBoxes = $packer->pack();

        /** @var array<string, array<int, true>> $groupToBoxIndexes */
        $groupToBoxIndexes = [];
        /** @var array<string, int> $groupMemberCounts */
        $groupMemberCounts = [];
        $packedItemObjects = [];
        $boxIndex = 0;
        foreach ($packedBoxes as $packedBox) {
            foreach ($packedBox->items as $packedItem) {
                $packedItemObjects[] = $packedItem->item;
                if ($packedItem->item instanceof LinkedTestItem) {
                    $group = $packedItem->item->getLinkedItemGroup();
                    $groupToBoxIndexes[$group][$boxIndex] = true;
                    $groupMemberCounts[$group] = ($groupMemberCounts[$group] ?? 0) + 1;
                }
            }
            ++$boxIndex;
        }

        self::assertCount(1, $groupToBoxIndexes['group-A'], 'group-A must not be split across boxes');
        self::assertCount(1, $groupToBoxIndexes['group-B'], 'group-B must not be split across boxes');
        self::assertSame(2, $groupMemberCounts['group-A'], 'Both members of group-A must be packed');
        self::assertSame(3, $groupMemberCounts['group-B'], 'All 3 members of group-B must be packed');

        self::assertCount(7, $packedItemObjects, 'No items should be lost during weight redistribution');
        self::assertSame(0, $packer->getUnpackedItems()->count());
    }

    /**
     * Ensures weight redistribution still functions correctly - moving regular items between
     * boxes to reduce weight variance - when a linked group is also present. The linked group
     * must remain intact and untouched (its members never move individually) while regular
     * items are freely used to optimize the weight balance.
     */
    public function testWeightRedistributionOptimizesWeightUsingRegularItemsAlongsideLinkedItems(): void
    {
        // Separate packer instance used only to observe the pre-redistribution (basic packing)
        // variance - doBasicPacking() consumes its packer's item list, so it cannot be reused
        // for the real pack() call below.
        $baselinePacker = new Packer();
        $baselinePacker->addBox(new TestBox('Box', 100, 100, 100, 0, 100, 100, 100, 45));
        $baselinePacker->addItem(new LinkedTestItem('G1', 10, 10, 10, 10, Rotation::BestFit, 'group-A'));
        $baselinePacker->addItem(new LinkedTestItem('G2', 10, 10, 10, 10, Rotation::BestFit, 'group-A'));
        $baselinePacker->addItem(new TestItem('R1', 10, 10, 10, 20, Rotation::BestFit));
        $baselinePacker->addItem(new TestItem('R2', 10, 10, 10, 5, Rotation::BestFit));
        $baselinePacker->addItem(new TestItem('R3', 10, 10, 10, 5, Rotation::BestFit));
        $baselinePacker->addItem(new TestItem('R4', 10, 10, 10, 5, Rotation::BestFit));
        $varianceBeforeRedistribution = $baselinePacker->doBasicPacking()->getWeightVariance();

        $packer = new Packer();
        $packer->addBox(new TestBox('Box', 100, 100, 100, 0, 100, 100, 100, 45));

        $g1 = new LinkedTestItem('G1', 10, 10, 10, 10, Rotation::BestFit, 'group-A');
        $g2 = new LinkedTestItem('G2', 10, 10, 10, 10, Rotation::BestFit, 'group-A');
        $r1 = new TestItem('R1', 10, 10, 10, 20, Rotation::BestFit);
        $r2 = new TestItem('R2', 10, 10, 10, 5, Rotation::BestFit);
        $r3 = new TestItem('R3', 10, 10, 10, 5, Rotation::BestFit);
        $r4 = new TestItem('R4', 10, 10, 10, 5, Rotation::BestFit);

        $packer->addItem($g1);
        $packer->addItem($g2);
        $packer->addItem($r1);
        $packer->addItem($r2);
        $packer->addItem($r3);
        $packer->addItem($r4);

        $packedBoxes = $packer->pack();

        $packedItemObjects = [];
        foreach ($packedBoxes as $packedBox) {
            $boxHasGroupMember = false;
            $boxGroupMemberCount = 0;
            foreach ($packedBox->items as $packedItem) {
                $packedItemObjects[] = $packedItem->item;
                if ($packedItem->item instanceof LinkedTestItem) {
                    $boxHasGroupMember = true;
                    ++$boxGroupMemberCount;
                }
            }

            if ($boxHasGroupMember) {
                self::assertSame(2, $boxGroupMemberCount, 'Both members of group-A must be packed together in the same box, not split');
            }
        }

        self::assertCount(6, $packedItemObjects, 'No items should be lost during weight redistribution');
        self::assertSame(0, $packer->getUnpackedItems()->count());

        self::assertLessThan($varianceBeforeRedistribution, $packedBoxes->getWeightVariance(), 'Weight redistribution should reduce variance by moving regular items, even with a linked group present');
    }
}
