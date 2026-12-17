<?php

namespace App\Modules\Cms\Filament\Resources;

use App\Modules\Cms\Filament\Resources\MediaResource\Pages;
use App\Modules\Cms\Models\Media;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Tenant media library (spec P2A-04): uploads are processed by
 * MediaService into tenant-scoped storage with responsive variants.
 */
class MediaResource extends Resource
{
    protected static ?string $model = Media::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-photo';

    protected static string|\UnitEnum|null $navigationGroup = 'Website';

    protected static ?string $navigationLabel = 'Media library';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            FileUpload::make('upload')
                ->label('Image')
                ->image()
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(8192)
                // Keep the UploadedFile so MediaService can validate
                // and store it through the tenant media pipeline
                // instead of Filament storing a bare path.
                ->storeFiles(false)
                ->required()
                ->visibleOn('create'),
            TextInput::make('alt_bn')->label('Alt text (বাংলা)')->maxLength(255),
            TextInput::make('alt_en')->label('Alt text (English)')->maxLength(255),
            Select::make('branch_id')
                ->label('Branch (optional)')
                ->relationship('branch', 'name')
                ->nullable(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            ImageColumn::make('path')->disk('public')->label('Image')->square(),
            TextColumn::make('alt_bn')->label('Alt (বাংলা)')->searchable(),
            TextColumn::make('alt_en')->label('Alt (EN)')->searchable(),
            TextColumn::make('width')->label('Size')->formatStateUsing(fn ($state, Media $r) => $r->width ? $r->width.'×'.$r->height : '—'),
            TextColumn::make('created_at')->dateTime()->label('Uploaded'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMedia::route('/'),
            'create' => Pages\CreateMedia::route('/create'),
            'edit' => Pages\EditMedia::route('/{record}/edit'),
        ];
    }
}
