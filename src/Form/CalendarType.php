<?php

declare(strict_types=1);

namespace App\Form;

use App\Domain\Helper\TimezoneHelper;
use App\Entity\Calendar\Calendar;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Create or rename a calendar: the three things about one a person chooses.
 *
 * Not on the form, deliberately, and each for its own reason. Visibility and
 * which calendar is the default are one-click toggles in the list rather than
 * fields behind a Save, because both are things you flip while looking at the
 * consequence. Role and account are not the user's to set — they say what
 * provisioned a calendar, and a form that let you turn an account's calendar
 * into a custom one would be a form that orphans everything extracted from that
 * account's mail.
 */
final class CalendarType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label'       => 'calendar.form.name',
                'constraints' => [
                    new NotBlank(message: 'calendar.name_required'),
                    // Matches the column. Without it a long name is a database
                    // error on flush rather than a message next to the field.
                    new Length(max: 120),
                ],
            ])
            // Expanded, and rendered as swatches by _calendar_color_widget in
            // the modal form theme — the same argument LabelType makes for its
            // colour field: nobody can pick a colour from a list of words.
            ->add('color', ChoiceType::class, [
                'label'       => 'calendar.form.color',
                'choices'     => self::colours($options['extra_colors']),
                'expanded'    => true,
                'choice_attr' => static fn (string $value): array => ['data-swatch' => $value],
                // Every choice is its own label, so translating them would send
                // "#2563eb" through the catalogue and log a miss per swatch.
                'choice_translation_domain' => false,
            ])
            ->add('timeZone', ChoiceType::class, [
                'label'       => 'calendar.form.time_zone',
                'choices'     => $this->zoneChoices(),
                // The empty option, and the default: null in the column, the
                // owner's zone whenever it is asked (#343). Not required, so
                // choosing it submits null rather than failing validation.
                'required'    => false,
                'placeholder' => 'calendar.form.time_zone_follow',
                // The zone a new event starts in, which is not obvious from a
                // field labelled "Time zone" sitting under a name. It names the
                // zone "follow" currently means, since the option cannot.
                'help'                         => 'calendar.form.time_zone_help',
                'help_translation_parameters'  => ['%zone%' => $options['owner_zone']],
                // IANA names are their own labels; see `color` above.
                'choice_translation_domain'    => false,
            ]);

        // A calendar without an account belongs to one workspace (#783): no
        // account group holds it. Not on the entity — workspaces live in the
        // user's settings, so the controller stores the choice there.
        if ([] !== $options['workspaces']) {
            $builder->add('workspace', ChoiceType::class, [
                'label'                     => 'calendar.form.workspace',
                'help'                      => 'calendar.form.workspace_help',
                'mapped'                    => false,
                'choices'                   => $options['workspaces'],
                'data'                      => $options['workspace'],
                'choice_translation_domain' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Calendar::class,
            // Workspace name => id, for a calendar without an account; empty
            // leaves the field off (an account's calendar, or one workspace).
            'workspaces' => [],
            'workspace'  => null,
        ]);
        $resolver->setAllowedTypes('workspaces', 'array');
        $resolver->setAllowedTypes('workspace', ['null', 'string']);

        // The zone "Follow plMail" stands for, named in the help text.
        $resolver->setRequired('owner_zone');
        $resolver->setAllowedTypes('owner_zone', 'string');

        // Offered after the eight: an imported theme's own colours, and the
        // calendar's current one. That may be a theme swatch still set on the
        // calendar after its palette was dropped, or a colour CalDAV or JMAP
        // set, and either would otherwise be an invalid choice on save.
        $resolver->setDefault('extra_colors', []);
        $resolver->setAllowedTypes('extra_colors', 'string[]');
    }

    /**
     * @param list<string> $extra
     *
     * @return array<string, string>
     */
    private static function colours(array $extra): array
    {
        // A backup restores a calendar's colour unchecked, and each choice
        // is written into a swatch's style.
        $extra = array_filter($extra, static fn (string $colour): bool => 1 === preg_match('/\A#[0-9a-f]{6}\z/i', $colour));

        // The current colour comes last. Keep its spelling for ChoiceType's
        // exact match, in the position of the first swatch of that colour.
        $colours = [];

        foreach ([...Calendar::COLORS, ...$extra] as $colour) {
            $colours[strtolower($colour)] = $colour;
        }

        return array_combine($colours, $colours);
    }

    /**
     * IANA identifiers, grouped by region into optgroups — the same shape and
     * the same source as the display-timezone picker in settings.
     *
     * @return array<string, array<string, string>>
     */
    private function zoneChoices(): array
    {
        $choices = [];

        foreach (TimezoneHelper::grouped() as $region => $identifiers) {
            $choices[$region] = array_combine($identifiers, $identifiers);
        }

        return $choices;
    }
}
