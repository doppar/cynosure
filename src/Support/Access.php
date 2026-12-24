<?php

namespace Doppar\Cynosure\Support;

use Doppar\Authorizer\Authorizer;
use Phaseolies\Database\Entity\Model;

class Access
{
    /**
     * @param Authorizer $guard
     * @param Settings $settings
     */
    public function __construct(
        private readonly Authorizer $guard,
        private readonly Settings $settings,
    ) {}

    /**
     * Determine if the current user may open the dashboard
     *
     * @return bool
     */
    public function canView(): bool
    {
        return $this->allows('view');
    }

    /**
     * Determine if the current user may control queues and failed jobs
     *
     * @return bool
     */
    public function canManage(): bool
    {
        return $this->canView() && $this->allows('manage');
    }

    /**
     * Get the current user's primary key for the log
     *
     * @return string|int|null
     */
    public function userId(): string|int|null
    {
        $user = $this->guard->resolveUser();

        return match (true) {
            $user instanceof Model => $user->getKey(),
            is_object($user) => $user->id ?? null,
            default => null,
        };
    }

    /**
     * Ask Guard about one of the configured abilities
     *
     * @param string $name
     * @return bool
     */
    private function allows(string $name): bool
    {
        $ability = $this->settings->get("abilities.{$name}");

        return is_string($ability) && $ability !== '' && $this->guard->allows($ability);
    }
}
