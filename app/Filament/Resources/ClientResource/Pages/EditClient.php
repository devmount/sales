<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use App\Models\Client;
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
                ClientResource::contactAction()->hidden(fn(Client $record) => blank($record->email)),
                DeleteAction::make()->icon('tabler-trash')->requiresConfirmation(),
            ])
                ->icon('tabler-dots-vertical')
                ->button()
                ->color('gray')
                ->hiddenLabel(),
        ];
    }
}
