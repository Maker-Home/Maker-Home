<?php

/*
 * A recurring donation is stopped from the portal, signed in, and no link stops one (docs/design.md PAY-18,
 * SEC-32). A stored link of the type that stopped one names a type that is no longer there, so each is
 * removed, with each exchange of it, and the stored value of its lifetime setting.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The type of link that stopped a donation. */
    private const string LINK_TYPE = 'stopDonation';

    /** The stored setting of that link's lifetime. */
    private const string SETTING = 'stopDonationLinkSeconds';

    /**
     * Remove the links of that type, their exchanges and the setting's stored value.
     */
    public function up(): void
    {
        $links = DB::table('single_purpose_links')->where('type', self::LINK_TYPE)->select('id');
        DB::table('link_exchanges')->whereIn('single_purpose_link_id', $links)->delete();
        DB::table('single_purpose_links')->where('type', self::LINK_TYPE)->delete();
        DB::table('settings')->where('name', self::SETTING)->delete();
    }
};
