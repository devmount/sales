<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                ClientResource::contactAction(),
                DeleteAction::make()->icon('tabler-trash')->requiresConfirmation(),
            ])
                ->icon('tabler-dots-vertical')
                ->button()
                ->color('gray')
                ->hiddenLabel(),
        ];
    }
}
