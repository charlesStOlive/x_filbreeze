<?php

namespace App\Models;

use CharlesStOlive\FilamentPermissionManager\Models\User as BaseUser;
use CharlesStOlive\FilamentTma\Support\HostedPanel;
use CharlesStOlive\MsGraphFilament\Models\MsgUserDraft;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\HasOne;

class User extends BaseUser
{
    /** L'espace EXT n'ouvre qu'à un compte rattaché à un client, ouvert, et au Super Admin qui le regarde. */
    public function canAccessPanel(Panel $panel): bool
    {
        return parent::canAccessPanel($panel) && (! HostedPanel::is($panel) || HostedPanel::admits($this));
    }

    public function msgUserDraft(): HasOne
    {
        return $this->hasOne(MsgUserDraft::class);
    }
}
