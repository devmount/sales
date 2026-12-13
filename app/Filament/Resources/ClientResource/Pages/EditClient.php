<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    /**
     * Eager load all relations needed by the stats to avoid one query per project and invoice
     */
    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load('projects.invoices.positions');
    }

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
