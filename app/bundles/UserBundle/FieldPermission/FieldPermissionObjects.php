<?php

declare(strict_types=1);

namespace Mautic\UserBundle\FieldPermission;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The objects that have field permissions, by name.
 */
final class FieldPermissionObjects implements ResetInterface
{
    /**
     * What Symfony accepts as the name of a form field, which the name of an object has to be.
     */
    private const string VALID_NAME = '/^[a-zA-Z0-9_][a-zA-Z0-9_\-:]{0,49}$/D';

    /**
     * @var array<string, FieldPermissionObjectInterface>|null
     */
    private ?array $objects = null;

    /**
     * @param iterable<FieldPermissionObjectProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(tag: FieldPermissionObjectProviderInterface::TAG)]
        private readonly iterable $providers,
    ) {
    }

    /**
     * @return array<string, FieldPermissionObjectInterface>
     */
    public function all(): array
    {
        if (null !== $this->objects) {
            return $this->objects;
        }

        $objects = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->getObjects() as $object) {
                $name = $object->getName();

                if (1 !== preg_match(self::VALID_NAME, $name)) {
                    throw new \LogicException(sprintf('"%s" can\'t be the name of an object with field permissions.', $name));
                }

                if (isset($objects[$name])) {
                    throw new \LogicException(sprintf('Two services provide field permissions for the object "%s".', $name));
                }

                $objects[$name] = $object;
            }
        }

        return $this->objects = $objects;
    }

    public function has(string $name): bool
    {
        return isset($this->all()[$name]);
    }

    /**
     * @throws \InvalidArgumentException when no service provides the object
     */
    public function get(string $name): FieldPermissionObjectInterface
    {
        return $this->all()[$name] ?? throw new \InvalidArgumentException(sprintf('No field permissions are registered for the object "%s".', $name));
    }

    public function reset(): void
    {
        $this->objects = null;
    }
}
