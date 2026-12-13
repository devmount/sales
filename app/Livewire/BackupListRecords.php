<?php

namespace App\Livewire;

use Filament\Tables\Table;
use ShuvroRoy\FilamentSpatieLaravelBackup\Components\BackupDestinationListRecords as BaseBackupDestinationListRecords;

/**
 * Backup list of the plugin with icon-only download and delete actions, like in the other tables
 * Named differently to not collide with the plugin's registered Livewire component name
 */
class BackupListRecords extends BaseBackupDestinationListRecords
{
    public function table(Table $table): Table
    {
        $table = parent::table($table);
        foreach ($table->getRecordActions() as $action) {
            $icon = match ($action->getName()) {
                'download' => 'tabler-download',
                'delete' => 'tabler-trash',
                default => $action->getIcon(),
            };
            $action->iconButton()->tooltip($action->getLabel())->icon($icon)->modalIcon($icon);
        }
        return $table;
    }
}
