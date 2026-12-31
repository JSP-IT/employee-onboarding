<?php

namespace App\Support;

/** The apps of Business Suite, by their ids, with their names in English and Finnish. */
final class SuiteApps
{
    /** @var array<string, array{en: string, fi: string}> */
    private const NAMES = [
        'business-calendar' => ['en' => 'Business Calendar', 'fi' => 'Vuosikello'],
        'business-checklists' => ['en' => 'Business Checklists', 'fi' => 'Tarkistuslistat'],
        'cashflow-planner' => ['en' => 'Cashflow Planner', 'fi' => 'Kassavirtasuunnittelu'],
        'contract-reminder' => ['en' => 'Contract Reminder', 'fi' => 'Sopimusmuistuttaja'],
        'csv-excel-toolbox' => ['en' => 'CSV and Excel Toolbox', 'fi' => 'CSV- ja Excel-työkalut'],
        'customer-management' => ['en' => 'Customer Management', 'fi' => 'Asiakkuudenhallinta'],
        'document-expiry-tracker' => ['en' => 'Document Expiry Tracker', 'fi' => 'Asiakirjaseuranta'],
        'employee-onboarding' => ['en' => 'Employee Onboarding', 'fi' => 'Perehdytys'],
        'equipment-checkout' => ['en' => 'Equipment Checkout', 'fi' => 'Lainausrekisteri'],
        'expense-calculator' => ['en' => 'Expense Calculator', 'fi' => 'Kululaskuri'],
        'handover-log' => ['en' => 'Handover Log', 'fi' => 'Vuoronvaihto'],
        'invoicing' => ['en' => 'Invoicing', 'fi' => 'Laskutus'],
        'meeting-minutes' => ['en' => 'Meeting Minutes', 'fi' => 'Kokousmuistio'],
        'mileage-tracker' => ['en' => 'Mileage Tracker', 'fi' => 'Ajopäiväkirja'],
        'office-booking' => ['en' => 'Office Booking', 'fi' => 'Tilavaraus'],
        'price-list-builder' => ['en' => 'Price List Builder', 'fi' => 'Hinnastotyökalu'],
        'project-management' => ['en' => 'Project Management', 'fi' => 'Projektinhallinta'],
        'quotation-calculator' => ['en' => 'Quotation Calculator', 'fi' => 'Tarjouslaskuri'],
        'staff-manager' => ['en' => 'Staff Manager', 'fi' => 'Henkilöstö'],
        'stock-counter' => ['en' => 'Stock Counter', 'fi' => 'Inventaariolaskuri'],
        'timesheet' => ['en' => 'Timesheet', 'fi' => 'Tuntikirjaus'],
    ];

    /**
     * The app's name in the language of the page. An app that is not in the list has the name it gives itself, if it is
     * known, or its id.
     */
    public static function name(string $app, string $own = ''): string
    {
        return self::NAMES[$app][app()->getLocale() === 'fi' ? 'fi' : 'en'] ?? ($own !== '' ? $own : $app);
    }
}
