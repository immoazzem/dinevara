<?php

namespace Database\Seeders;

use App\Modules\Cms\MediaService;
use App\Modules\Cms\SiteContentService;
use App\Modules\Floor\Models\Branch;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Demo public-website content for the Dhaka Darbar tenant: media
 * from committed photo assets plus published BN/EN sections, so the
 * Phase 2A site is demonstrable immediately after seeding.
 */
class CmsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->where('slug', 'dhaka-darbar')->firstOrFail();
        $branch = Branch::query()->where('tenant_id', $tenant->id)->where('slug', 'main')->firstOrFail();
        $mediaService = app(MediaService::class);
        $contents = app(SiteContentService::class);

        $photos = [
            'hero-biryani.jpg' => ['Mutton kacchi biryani in a brass handi', 'পিতলের হাঁড়িতে মাটন কাচ্চি বিরিয়ানি'],
            'kebab.jpg' => ['Grilled chicken tikka kebab skewers', 'গ্রিল করা চিকেন টিক্কা কাবাব'],
            'interior.jpg' => ['Warm, elegant dining room', 'উষ্ণ ও মার্জিত খাবার ঘর'],
            'dessert.jpg' => ['Borhani and firni in clay bowls', 'মাটির বাটিতে বোরহানি ও ফিরনি'],
        ];

        $mediaIds = [];
        foreach ($photos as $file => [$altEn, $altBn]) {
            $source = database_path('seeders/assets/'.$file);
            if (! is_file($source)) {
                continue;
            }
            $path = 'media/'.$tenant->id.'/demo-'.$file;
            Storage::disk('public')->put($path, file_get_contents($source));
            $mediaIds[$file] = $mediaService->register($path, 'image/jpeg', $tenant, $branch->id, $altEn, $altBn)->id;
        }

        $bn = [
            'hero' => [
                'site_name_bn' => 'ঢাকা দরবার',
                'headline' => 'ঢাকার প্রিয় কাচ্চি, ধীরে রান্না করা।',
                'subheadline' => 'খাঁটি বাংলাদেশি রেসিপি — প্রতিদিন তাজা, মোহাম্মদপুরে।',
                'cta_label' => 'মেনু দেখুন',
                'media_id' => $mediaIds['hero-biryani.jpg'] ?? null,
            ],
            'today' => ['text' => 'আজকের বিশেষ: মাটন কাচ্চি বিরিয়ানি', 'hours' => 'প্রতিদিন সকাল ১১টা – রাত ১১টা'],
            'highlights' => [
                'heading' => 'ঘরের প্রিয় পদ',
                'items' => [
                    ['title' => 'মাটন কাচ্চি বিরিয়ানি', 'text' => 'কাঁচা মাংস ও বাসমতির স্তরে ধীরে রান্না — আমাদের স্বাক্ষর পদ।', 'media_id' => $mediaIds['hero-biryani.jpg'] ?? null],
                    ['title' => 'চিকেন টিক্কা কাবাব', 'text' => 'কয়লার আগুনে ঝলসানো, পুদিনা চাটনি সহ।', 'media_id' => $mediaIds['kebab.jpg'] ?? null],
                    ['title' => 'বোরহানি ও ফিরনি', 'text' => 'খাবারের শেষে ঠান্ডা বোরহানি আর মাটির বাটির ফিরনি।', 'media_id' => $mediaIds['dessert.jpg'] ?? null],
                ],
            ],
            'about' => [
                'heading' => 'আমাদের গল্প',
                'body' => 'ঢাকা দরবার শুরু হয়েছিল একটি সাধারণ বিশ্বাস নিয়ে — ভালো খাবার মানে যত্ন। প্রতিদিন সকালে তাজা মাংস ও সবজি, নিজস্ব মসলা মিশ্রণ, আর প্রতিটি হাঁড়িতে ধৈর্য। পরিবার নিয়ে আসুন, ধীরে খান।',
                'media_id' => $mediaIds['interior.jpg'] ?? null,
            ],
            'offers' => [
                'heading' => 'অফার',
                'items' => [
                    ['title' => 'পরিবার প্যাকেজ', 'text' => '৪ জনের কাচ্চি প্যাকেজে বোরহানি ফ্রি — শুক্রবার ও শনিবার।'],
                    ['title' => 'দুপুরের অফার', 'text' => 'কর্মদিবসে দুপুর ১২টা–৩টা: বিরিয়ানিতে ১০% ছাড়।'],
                ],
            ],
            'gallery' => ['heading' => 'গ্যালারি', 'media_ids' => array_values($mediaIds)],
            'visit' => [
                'heading' => 'আসুন',
                'address' => 'মোহাম্মদপুর, ঢাকা ১২০৭',
                'phone' => '+8801XXXXXXXXX',
                'hours' => [
                    ['day' => 'শনিবার – বৃহস্পতিবার', 'time' => 'সকাল ১১টা – রাত ১১টা'],
                    ['day' => 'শুক্রবার', 'time' => 'দুপুর ২টা – রাত ১১টা'],
                ],
            ],
        ];

        $en = [
            'hero' => [
                'headline' => 'Dhaka’s beloved kacchi, cooked slow.',
                'subheadline' => 'Authentic Bangladeshi recipes — fresh daily in Mohammadpur.',
                'cta_label' => 'See the menu',
                'media_id' => $mediaIds['hero-biryani.jpg'] ?? null,
            ],
            'today' => ['text' => 'Today’s special: Mutton Kacchi Biryani', 'hours' => 'Open daily 11am – 11pm'],
            'highlights' => [
                'heading' => 'House favourites',
                'items' => [
                    ['title' => 'Mutton Kacchi Biryani', 'text' => 'Raw mutton layered with basmati and slow-cooked — our signature.', 'media_id' => $mediaIds['hero-biryani.jpg'] ?? null],
                    ['title' => 'Chicken Tikka Kebab', 'text' => 'Charcoal-grilled, served with mint chutney.', 'media_id' => $mediaIds['kebab.jpg'] ?? null],
                    ['title' => 'Borhani & Firni', 'text' => 'Chilled borhani and clay-bowl firni to finish.', 'media_id' => $mediaIds['dessert.jpg'] ?? null],
                ],
            ],
            'about' => [
                'heading' => 'Our story',
                'body' => 'Dhaka Darbar began with a simple belief — good food takes care. Fresh meat and vegetables every morning, our own spice blends, and patience in every handi. Bring the family, eat slowly.',
                'media_id' => $mediaIds['interior.jpg'] ?? null,
            ],
            'offers' => [
                'heading' => 'Offers',
                'items' => [
                    ['title' => 'Family package', 'text' => 'Free borhani with the 4-person kacchi package — Friday & Saturday.'],
                    ['title' => 'Lunch offer', 'text' => 'Weekdays 12–3pm: 10% off biryani.'],
                ],
            ],
            'gallery' => ['heading' => 'Gallery', 'media_ids' => array_values($mediaIds)],
            'visit' => [
                'heading' => 'Visit us',
                'address' => 'Mohammadpur, Dhaka 1207',
                'phone' => '+8801XXXXXXXXX',
                'hours' => [
                    ['day' => 'Saturday – Thursday', 'time' => '11am – 11pm'],
                    ['day' => 'Friday', 'time' => '2pm – 11pm'],
                ],
            ],
        ];

        foreach (['bn' => $bn, 'en' => $en] as $locale => $sections) {
            foreach ($sections as $section => $content) {
                $contents->saveDraft($tenant, $section, $locale, $content);
                $contents->publish($tenant, $section, $locale, null, 'Demo seed');
            }
        }
    }
}
