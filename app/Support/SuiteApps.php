<?php

namespace App\Support;

/** The apps of JSP-IT Business Suite, by their ids, for naming where a task came from. */
final class SuiteApps
{
    /** @var array<string, string> */
    private const NAMES = [
        'business-calendar' => 'Business Calendar',
        'business-checklists' => 'Business Checklists',
        'contract-reminder' => 'Contract Reminder',
        'document-expiry-tracker' => 'Document Expiry Tracker',
        'employee-onboarding' => 'Employee Onboarding',
        'meeting-minutes' => 'Meeting Minutes',
        'office-booking' => 'Office Booking',
        'price-list-builder' => 'Price List Builder',
        'quotation-calculator' => 'Quotation Calculator',
    ];

    /** The app's name, or its id for an app that is not in the list. */
    public static function name(string $app): string
    {
        return self::NAMES[$app] ?? $app;
    }
}
