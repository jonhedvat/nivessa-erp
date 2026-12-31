<?php

namespace App\Support;

/**
 * Staff commission rates, by the date of the SALE (Sarah 2026-12-31).
 *
 *   Sales before 2027-01-01: listing 2%, sales goal bonus 2% (4% in peak hours).
 *   Sales from 2027-01-01:   listing 3%, sales goal bonus 2.5% at all hours.
 *
 * Commission owed is recomputed from every past sale, so a rate must never be
 * changed in place: that would re-price sales already paid out. Add a date.
 */
class PayRates
{
    const NEW_RATES_FROM = '2027-01-01';

    private static function isNew($saleDate)
    {
        return strcmp(substr((string) $saleDate, 0, 10), self::NEW_RATES_FROM) >= 0;
    }

    /** Listing commission rate for a sale on this date (Y-m-d, time allowed). */
    public static function listing($saleDate)
    {
        return self::isNew($saleDate) ? 0.03 : 0.02;
    }

    /** The same listing rate as SQL, for queries that sum in the database. */
    public static function listingSql($dateColumn = 't.transaction_date')
    {
        return "(CASE WHEN {$dateColumn} >= '" . self::NEW_RATES_FROM . " 00:00:00' THEN 0.03 ELSE 0.02 END)";
    }

    /** Sales goal bonus on the dollars rung over that day's goal. */
    public static function goalBonus($over, $peakShare, $saleDate)
    {
        if (self::isNew($saleDate)) {
            return $over * 0.025;
        }
        return $over * $peakShare * 0.04 + $over * (1 - $peakShare) * 0.02;
    }
}
