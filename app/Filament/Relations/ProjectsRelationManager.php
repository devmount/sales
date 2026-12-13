<?php

namespace App\Filament\Relations;

use App\Filament\Resources\ProjectResource;
use App\Models\Client;
use App\Models\Project;
use Carbon\Carbon;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProjectsRelationManager extends RelationManager
{
    protected static string $relationship = 'projects';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            // Eager load relations needed for the computed progress column
            ->modifyQueryUsing(fn(Builder $query) => $query->with('invoices.positions'))
            ->columns([
                TextColumn::make('title')
                    ->label(__('title'))
                    ->searchable()
                    ->sortable()
                    ->tooltip(fn(Project $record): ?string => $record->description),
                TextColumn::make('date_range')
                    ->label(__('dateRange'))
                    ->state(
                        fn(Project $record): string => Carbon::parse($record->start_at)
                        ->isoFormat('ll') . ' - ' . ($record->due_at ? Carbon::parse($record->due_at)->isoFormat('ll') : '∞'),
                    ),
                TextColumn::make('scope')
                    ->label(__('scope'))
                    ->state(fn(Project $record): string => $record->scope_with_label),
                TextColumn::make('price_per_unit')
                    ->label(__('price'))
                    ->state(fn(Project $record): string => $record->price_per_unit),
                TextColumn::make('progress')
                    ->label(__('progress'))
                    ->state(fn(Project $record): string => $record->hours_with_label),
                TextColumn::make('created_at')
                    ->label(__('createdAt'))
                    ->datetime('j. F Y, H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('updatedAt'))
                    ->datetime('j. F Y, H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('start_at', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->icon('tabler-plus')
                    ->label(__('create'))
                    ->schema(ProjectResource::formFields())
                    ->mountUsing(function (Schema $schema) {
                        $schema->fill();
                        if ($this->getOwnerRecord() instanceof Client) {
                            $schema->fillPartially(['client_id' => $this->getOwnerRecord()->getKey()], ['client_id']);
                        }
                    })
                    ->slideOver()
                    ->modalWidth(Width::Large)
                    ->after(fn() => $this->dispatch('refresh-page')),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->icon('tabler-edit')
                        ->schema(ProjectResource::formFields())
                        ->slideOver()
                        ->modalWidth(Width::Large)
                        ->after(fn() => $this->dispatch('refresh-page')),
                    ReplicateAction::make()
                        ->icon('tabler-copy')
                        ->schema(ProjectResource::formFields())
                        ->slideOver()
                        ->modalWidth(Width::Large)
                        ->after(fn() => $this->dispatch('refresh-page')),
                    DeleteAction::make()
                        ->icon('tabler-trash')
                        ->requiresConfirmation()
                        ->modalDescription(__('deleteProjectDescription'))
                        ->after(fn() => $this->dispatch('refresh-page')),
                ])
                ->icon('tabler-dots-vertical'),
            ]);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return trans_choice('project', 2);
    }

    public static function getModelLabel(): string
    {
        return trans_choice('project', 1);
    }

    public static function getPluralModelLabel(): string
    {
        return trans_choice('project', 2);
    }
}
