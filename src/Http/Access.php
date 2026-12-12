<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use InvalidArgumentException;

/**
 * Who may call a route: any one of the requirements will do — the guards of `auth:sanctum,api` are two of them.
 * A route open to anyone has no Access at all.
 */
final readonly class Access
{
    /**
     * @param non-empty-list<Requirement> $requirements
     * @param bool                        $mayDeny      the framework may refuse even a caller who meets a
     *                                                  requirement — a voter, an expression — so a 403 is possible
     *                                                  though no role is named
     */
    public function __construct(
        public array $requirements,
        public bool $mayDeny = false,
    ) {
        if ($requirements === []) {
            throw new InvalidArgumentException('Access names at least one requirement; an open route has none.');
        }
    }

    /**
     * Whether a caller who is let in may still be refused: a role to carry, or a check the description cannot see.
     */
    public function canForbid(): bool
    {
        if ($this->mayDeny) {
            return true;
        }

        foreach ($this->requirements as $requirement) {
            if ($requirement->roles !== []) {
                return true;
            }
        }

        return false;
    }
}
