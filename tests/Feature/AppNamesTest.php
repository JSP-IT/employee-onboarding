<?php

namespace Tests\Feature;

use App\Support\SuiteApps;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Every app of the suite has one name in each language, and the two are never mixed. */
class AppNamesTest extends TestCase
{
    /** @var array<string, array{string, string}> The id, and the English and the Finnish name. */
    private const NAMES = [
        'business-calendar' => ['Business Calendar', 'Vuosikello'],
        'business-checklists' => ['Business Checklists', 'Tarkistuslistat'],
        'cashflow-planner' => ['Cashflow Planner', 'Kassavirtasuunnittelu'],
        'contract-reminder' => ['Contract Reminder', 'Sopimusmuistuttaja'],
        'csv-excel-toolbox' => ['CSV and Excel Toolbox', 'CSV- ja Excel-työkalut'],
        'customer-management' => ['Customer Management', 'Asiakkuudenhallinta'],
        'document-expiry-tracker' => ['Document Expiry Tracker', 'Asiakirjaseuranta'],
        'employee-onboarding' => ['Employee Onboarding', 'Perehdytys'],
        'equipment-checkout' => ['Equipment Checkout', 'Lainausrekisteri'],
        'expense-calculator' => ['Expense Calculator', 'Kululaskuri'],
        'handover-log' => ['Handover Log', 'Vuoronvaihto'],
        'invoicing' => ['Invoicing', 'Laskutus'],
        'meeting-minutes' => ['Meeting Minutes', 'Kokousmuistio'],
        'mileage-tracker' => ['Mileage Tracker', 'Ajopäiväkirja'],
        'office-booking' => ['Office Booking', 'Tilavaraus'],
        'price-list-builder' => ['Price List Builder', 'Hinnastotyökalu'],
        'project-management' => ['Project Management', 'Projektinhallinta'],
        'quotation-calculator' => ['Quotation Calculator', 'Tarjouslaskuri'],
        'staff-manager' => ['Staff Manager', 'Henkilöstö'],
        'stock-counter' => ['Stock Counter', 'Inventaariolaskuri'],
        'timesheet' => ['Timesheet', 'Tuntikirjaus'],
    ];

    public function test_every_app_has_its_name_in_both_languages(): void
    {
        foreach (self::NAMES as $id => [$english, $finnish]) {
            app()->setLocale('en');
            $this->assertSame($english, SuiteApps::name($id));
            app()->setLocale('fi');
            $this->assertSame($finnish, SuiteApps::name($id));
            $this->assertSame($finnish, SuiteApps::name($id, $english), 'A known app has our name for it, whatever it calls itself.');
        }
        $this->assertSame('another-app', SuiteApps::name('another-app'));
        $this->assertSame('Another App', SuiteApps::name('another-app', 'Another App'));
        $this->assertSame(self::NAMES['employee-onboarding'], [__('app.name', [], 'en'), __('app.name', [], 'fi')]);
    }

    public function test_the_texts_have_only_the_names_of_their_own_language(): void
    {
        foreach (['fi' => 0, 'en' => 1] as $locale => $other) {
            $count = 0;
            foreach (File::allFiles(lang_path($locale)) as $file) {
                foreach (Arr::dot(require $file->getPathname()) as $key => $text) {
                    if (! is_string($text)) {
                        continue;
                    }
                    $count++;
                    foreach (self::NAMES as $names) {
                        // As a word: Perehdytysraportti is not the app Perehdytys.
                        $this->assertDoesNotMatchRegularExpression('/\b'.preg_quote($names[$other], '/').'\b/u', $text, $locale.' '.$file->getFilename().' '.$key);
                    }
                    $this->assertDoesNotMatchRegularExpression('/\bJSP-(?!IT Solutions\b)/u', $text, $locale.' '.$file->getFilename().' '.$key);
                }
            }
            $this->assertGreaterThan(100, $count);
        }
    }
}
