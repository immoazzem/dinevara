<?php

namespace App\Modules\Cms\Filament\Resources\SiteContentResource\RelationManagers;

use App\Modules\Cms\Models\SiteContentRevision;
use App\Modules\Cms\SiteContentService;
use App\Modules\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class RevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'Published revisions';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('revision_no')->label('Revision'),
                TextColumn::make('change_note')->placeholder('—'),
                TextColumn::make('created_at')->dateTime()->label('Published at'),
            ])
            ->recordActions([
                Action::make('rollback')
                    ->authorize(fn (SiteContentRevision $record) => Gate::allows('update', $record->siteContent))
                    ->label('Roll back to this')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->requiresConfirmation()
                    ->action(function (SiteContentRevision $record) {
                        $membershipId = app(TenantContext::class)->membership()?->id;
                        app(SiteContentService::class)->rollback($record, $membershipId);
                        Notification::make()->success()->title('Rolled back as a new revision')->send();
                    }),
            ]);
    }
}
