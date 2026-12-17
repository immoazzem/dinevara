<?php

namespace App\Modules\Cms\Filament\Resources\SiteContentResource\Pages;

use App\Modules\Cms\Filament\Resources\SiteContentResource;
use App\Modules\Cms\Models\SiteContent;
use App\Modules\Cms\SiteContentService;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditSiteContent extends EditRecord
{
    protected static string $resource = SiteContentResource::class;

    /** Flat form fields <-> content JSON mapping, per section. */
    public static function packContent(array $data): array
    {
        $content = [];
        foreach (['headline', 'subheadline', 'cta_label', 'media_id', 'text', 'heading', 'body', 'items', 'media_ids', 'address', 'phone', 'map_url', 'hours'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                $content[$key] = $data[$key];
            }
        }
        if (! empty($data['hours_text'])) {
            $content['hours'] = $data['hours_text'];
        }

        return [
            'section_key' => $data['section_key'],
            'locale' => $data['locale'],
            'content' => $content,
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $content = $this->record->content ?? [];
        foreach ($content as $key => $value) {
            if ($key === 'hours' && is_string($value)) {
                $data['hours_text'] = $value;
            } else {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var SiteContent $record */
        $record = $this->record;

        return ['content' => self::packContent(array_merge($data, [
            'section_key' => $record->section_key,
            'locale' => $record->locale,
        ]))['content']];
    }

    private function tenant(): Tenant
    {
        $tenant = Filament::getTenant();
        assert($tenant instanceof Tenant);

        return $tenant;
    }

    private function siteContent(): SiteContent
    {
        /** @var SiteContent $record */
        $record = $this->record;

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('Preview')
                ->icon('heroicon-o-eye')
                ->url(fn () => route('public.home', ['tenant' => $this->tenant()->slug]).'?preview=1&lang='.$this->siteContent()->locale)
                ->openUrlInNewTab(),
            Action::make('publish')
                ->authorize('update', $this->siteContent())
                ->label('Publish')
                ->icon('heroicon-o-arrow-up-circle')
                ->color('success')
                ->requiresConfirmation()
                ->action(function () {
                    $membershipId = app(TenantContext::class)->membership()?->id;
                    app(SiteContentService::class)->publish($this->tenant(), $this->siteContent()->section_key, $this->siteContent()->locale, $membershipId);
                    Notification::make()->success()->title('Published')->send();
                    $this->refreshFormData(['is_published', 'version', 'published_at']);
                }),
            Action::make('unpublish')
                ->authorize('update', $this->siteContent())
                ->label('Unpublish')
                ->icon('heroicon-o-eye-slash')
                ->color('gray')
                ->visible(fn () => $this->siteContent()->is_published)
                ->action(function () {
                    app(SiteContentService::class)->unpublish($this->tenant(), $this->siteContent()->section_key, $this->siteContent()->locale);
                    Notification::make()->success()->title('Unpublished')->send();
                    $this->refreshFormData(['is_published']);
                }),
        ];
    }
}
