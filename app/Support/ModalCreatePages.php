<?php

namespace App\Support;

use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\File;

/** Slugs of staff resources whose "New" button opens a pop-up (ManageRecords) rather than a /create page. */
class ModalCreatePages
{
    /** @return list<string> */
    public static function slugs(): array
    {
        static $slugs;
        if ($slugs !== null) {
            return $slugs;
        }
        $slugs = [];
        foreach (File::glob(app_path('Filament/Resources/*/*Resource.php')) as $file) {
            $class = 'App\\Filament\\Resources\\'.basename(dirname($file)).'\\'.basename($file, '.php');
            if (! class_exists($class)) {
                continue;
            }
            $pages = $class::getPages();
            if (! isset($pages['create']) && isset($pages['index']) && is_subclass_of($pages['index']->getPage(), ManageRecords::class)) {
                $slugs[] = $class::getSlug();
            }
        }

        return $slugs;
    }
}
