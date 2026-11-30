<?php

declare(strict_types=1);

namespace App\Tests\Form;

use App\Entity\Calendar\Calendar;
use App\Form\CalendarType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * A calendar's colour picker offers the eight, then an imported theme's
 * terminal colours, and only ever a `#rrggbb`, since each choice is written
 * into a swatch's style.
 */
final class CalendarColourChoicesTest extends KernelTestCase
{
    public function testAnImportedThemesColoursFollowTheEight(): void
    {
        self::assertSame([...Calendar::COLORS, '#7aa2f7', '#f7768e'], self::choices(['#7aa2f7', '#f7768e', Calendar::COLORS[0]]));
    }

    public function testTheStoredSpellingWinsWithoutAddingAnotherSwatch(): void
    {
        $expected = Calendar::COLORS;
        $expected[0] = strtoupper($expected[0]);

        self::assertSame([...$expected, '#7aa2f7'], self::choices(['#7AA2F7', '#7aa2f7', $expected[0]]));
    }

    public function testNothingButAHexColourReachesASwatch(): void
    {
        self::assertSame(Calendar::COLORS, self::choices(['red;background:url(x)', '#abc', '#7aa2f7"']));
    }

    /**
     * @param list<string> $extra
     *
     * @return list<string>
     */
    private static function choices(array $extra): array
    {
        self::bootKernel();

        /** @var FormFactoryInterface $forms */
        $forms = self::getContainer()->get('form.factory');
        $form  = $forms->create(CalendarType::class, null, ['owner_zone' => 'UTC', 'extra_colors' => $extra, 'csrf_protection' => false]);

        /** @var list<ChoiceView> $choices */
        $choices = $form->createView()['color']->vars['choices'];

        return array_values(array_map(static fn (ChoiceView $choice): string => $choice->value, $choices));
    }
}
