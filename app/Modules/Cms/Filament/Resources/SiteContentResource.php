<?php

namespace App\Modules\Cms\Filament\Resources;

use App\Modules\Cms\Filament\Resources\SiteContentResource\Pages;
use App\Modules\Cms\Filament\Resources\SiteContentResource\RelationManagers\RevisionsRelationManager;
use App\Modules\Cms\Models\Media;
use App\Modules\Cms\Models\SiteContent;
use App\Modules\Cms\SiteContentService;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Owner editing for public-site sections (spec P2A-02). Saving edits
 * the draft; publishing snapshots it into a revision. Field sets are
 * section-specific so owners never see raw JSON.
 */
class SiteContentResource extends Resource
{
    protected static ?string $model = SiteContent::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string|\UnitEnum|null $navigationGroup = 'Website';

    protected static ?string $navigationLabel = 'Site content';

    public static function form(Schema $schema): Schema
    {
        $mediaOptions = fn () => Media::query()->orderByDesc('id')->get()
            ->mapWithKeys(fn (Media $m) => [$m->id => ($m->alt_en ?: basename($m->path)).' (#'.$m->id.')'])
            ->all();

        $sectionIs = fn (string ...$sections) => fn (Get $get) => in_array($get('section_key'), $sections, true);

        return $schema->components([
            Select::make('section_key')
                ->options(array_combine(SiteContentService::SECTIONS, SiteContentService::SECTIONS))
                ->required()
                ->disabledOn('edit')
                ->live(),
            Select::make('locale')
                ->options(['bn' => 'বাংলা', 'en' => 'English'])
                ->required()
                ->disabledOn('edit'),

            // Hero
            TextInput::make('headline')->maxLength(160)->visible($sectionIs('hero')),
            Textarea::make('subheadline')->rows(2)->visible($sectionIs('hero')),
            TextInput::make('cta_label')->maxLength(60)->visible($sectionIs('hero')),
            Select::make('media_id')->label('Hero image')->options($mediaOptions)->visible($sectionIs('hero', 'about')),

            // Today strip
            TextInput::make('text')->label('Today text')->maxLength(200)->visible($sectionIs('today')),
            TextInput::make('hours_text')->label('Hours note')->maxLength(120)->visible($sectionIs('today')),

            // Shared heading
            TextInput::make('heading')->maxLength(120)->visible($sectionIs('highlights', 'about', 'offers', 'gallery', 'visit')),
            Textarea::make('body')->rows(5)->visible($sectionIs('about')),

            // Highlights / offers items
            Repeater::make('items')
                ->schema([
                    TextInput::make('title')->required()->maxLength(120),
                    Textarea::make('text')->rows(2),
                    Select::make('media_id')->label('Image')->options($mediaOptions),
                ])
                ->visible($sectionIs('highlights', 'offers')),

            // Gallery
            Select::make('media_ids')->label('Gallery images')->multiple()->options($mediaOptions)->visible($sectionIs('gallery')),

            // Visit
            TextInput::make('address')->maxLength(200)->visible($sectionIs('visit')),
            TextInput::make('phone')->maxLength(32)->visible($sectionIs('visit')),
            TextInput::make('map_url')->url()->maxLength(500)->visible($sectionIs('visit')),
            Repeater::make('hours')
                ->schema([
                    TextInput::make('day')->required()->maxLength(80),
                    TextInput::make('time')->required()->maxLength(80),
                ])
                ->visible($sectionIs('visit')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('section_key')->label('Section')->searchable(),
            TextColumn::make('locale')->label('Language'),
            IconColumn::make('is_published')->label('Published')->boolean(),
            TextColumn::make('version')->label('Revision'),
            TextColumn::make('published_at')->dateTime()->placeholder('—'),
            TextColumn::make('updated_at')->dateTime()->label('Draft updated'),
        ]);
    }

    public static function getRelations(): array
    {
        return [RevisionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSiteContents::route('/'),
            'create' => Pages\CreateSiteContent::route('/create'),
            'edit' => Pages\EditSiteContent::route('/{record}/edit'),
        ];
    }
}
