<?php

namespace App\Routing;

use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;

/**
 * Laravel schedules a full rebuild per module when the application boots.
 * Coalesce those requests until the next lookup, within this router only.
 */
final class BootstrapRouteCollection extends RouteCollection
{
    private bool $registering = true;
    private bool $pendingNames = false;
    private bool $pendingActions = false;

    public function refreshNameLookups()
    {
        if ($this->registering) {
            $this->pendingNames = true;
            return;
        }
        parent::refreshNameLookups();
    }

    public function refreshActionLookups()
    {
        if ($this->registering) {
            $this->pendingActions = true;
            return;
        }
        parent::refreshActionLookups();
    }

    private function refreshPendingNames(): void
    {
        if ($this->pendingNames) {
            parent::refreshNameLookups();
            $this->pendingNames = false;
        }
    }

    private function refreshPendingActions(): void
    {
        if ($this->pendingActions) {
            parent::refreshActionLookups();
            $this->pendingActions = false;
        }
    }

    public function getByName($name)
    {
        $this->refreshPendingNames();
        return parent::getByName($name);
    }

    public function getRoutesByName()
    {
        $this->refreshPendingNames();
        return parent::getRoutesByName();
    }

    public function getByAction($action)
    {
        $this->refreshPendingActions();
        return parent::getByAction($action);
    }

    public function match(Request $request)
    {
        $this->registering = false;
        $this->refreshPendingNames();
        $this->refreshPendingActions();
        return parent::match($request);
    }
}
