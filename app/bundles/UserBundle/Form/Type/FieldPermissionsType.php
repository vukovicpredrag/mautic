<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Form\Type;

use Mautic\UserBundle\FieldPermission\FieldPermissionObjects;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

/**
 * What a role may do with the fields of each object that has field permissions.
 *
 * Only the fields the role is kept from are posted, as two lists of aliases per object. The checkboxes of the screen
 * aren't posted themselves, so the size of the request doesn't grow with the number of fields, and a field the form
 * doesn't mention, like one that was created while the form was open, stays open.
 *
 * @extends AbstractType<array<string, array<string, array{view?: bool, edit?: bool}>>>
 */
final class FieldPermissionsType extends AbstractType
{
    /**
     * The fields of an object the role can't view, and so can't edit either.
     */
    public const string HIDDEN = 'hidden';

    /**
     * The fields of an object the role can view but can't edit.
     */
    public const string READ_ONLY = 'readOnly';

    private const string SEPARATOR = ',';

    public function __construct(
        private readonly FieldPermissionObjects $fieldPermissionObjects,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ($this->fieldPermissionObjects->all() as $name => $object) {
            $builder->add(
                $builder->create((string) $name, FormType::class, ['label' => $object->getLabel()])
                    ->add(self::HIDDEN, HiddenType::class, ['required' => false])
                    ->add(self::READ_ONLY, HiddenType::class, ['required' => false])
            );
        }

        $builder->addModelTransformer(new CallbackTransformer($this->toLists(...), $this->toPermissions(...)));
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $objects = [];
        foreach ($this->fieldPermissionObjects->all() as $name => $object) {
            $hidden   = $this->toAliases($form->get((string) $name)->get(self::HIDDEN)->getViewData());
            $readOnly = $this->toAliases($form->get((string) $name)->get(self::READ_ONLY)->getViewData());
            $fields   = [];

            foreach ($object->getFields() as $alias => $label) {
                $canView               = !in_array((string) $alias, $hidden, true);
                $fields[(string) $alias] = [
                    'label' => $label,
                    'view'  => $canView,
                    'edit'  => $canView && !in_array((string) $alias, $readOnly, true),
                ];
            }

            $objects[(string) $name] = ['label' => $object->getLabel(), 'fields' => $fields];
        }

        $view->vars['objects'] = $objects;
    }

    public function getBlockPrefix(): string
    {
        return 'field_permissions';
    }

    /**
     * @param array<string, array<string, array{view?: bool, edit?: bool}>>|null $permissions
     *
     * @return array<string, array<string, string>>
     */
    private function toLists(?array $permissions): array
    {
        $lists = [];
        foreach ($permissions ?? [] as $object => $fields) {
            $hidden   = array_keys(array_filter($fields, static fn (array $permission): bool => !($permission['view'] ?? true)));
            $readOnly = array_keys(array_filter($fields, static fn (array $permission): bool => ($permission['view'] ?? true) && !($permission['edit'] ?? true)));

            $lists[$object] = [
                self::HIDDEN    => implode(self::SEPARATOR, $hidden),
                self::READ_ONLY => implode(self::SEPARATOR, $readOnly),
            ];
        }

        return $lists;
    }

    /**
     * @param array<string, array<string, string|null>>|null $lists
     *
     * @return array<string, array<string, array{view?: bool, edit?: bool}>>
     */
    private function toPermissions(?array $lists): array
    {
        $permissions = [];
        foreach ($this->fieldPermissionObjects->all() as $name => $object) {
            $known = $object->getFields();
            // A field that was deleted while the form was open is no reason to refuse the role
            $keep                     = static fn (string $alias): bool => isset($known[$alias]);
            $permissions[(string) $name] = [];

            foreach (array_filter($this->toAliases($lists[$name][self::READ_ONLY] ?? null), $keep) as $alias) {
                $permissions[(string) $name][$alias] = ['edit' => false];
            }

            foreach (array_filter($this->toAliases($lists[$name][self::HIDDEN] ?? null), $keep) as $alias) {
                $permissions[(string) $name][$alias] = ['view' => false];
            }
        }

        return $permissions;
    }

    /**
     * @return string[]
     */
    private function toAliases(mixed $list): array
    {
        if (!is_string($list) || '' === $list) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(trim(...), explode(self::SEPARATOR, $list)), static fn (string $alias): bool => '' !== $alias)));
    }
}
