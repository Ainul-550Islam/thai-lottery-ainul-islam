<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Affiliate\ReferralCenterPageQuery;
use App\Services\Affiliate\ReferralCenterPageService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Server-rendered Referral & Affiliate Center pages. Each page asks ReferralCenterPageService for just the blocks
 * it draws and hands the payload to the configured host view.
 *
 * The signed-in member is the only owner of what is shown: no route or query value ever selects another member's
 * agent profile, and the pages read through the same ReferralCenterService the JSON API and the dashboard use.
 */
final class ReferralCenterPageController extends Controller
{
    /** @var array<string, array{title: string, sections: list<string>}> */
    private const PAGES = [
        'center' => ['title' => 'Referral & Affiliate Center', 'sections' => ['link', 'stats', 'commission', 'team']],
        'link' => ['title' => 'Referral Link', 'sections' => ['link', 'stats']],
        'qr' => ['title' => 'QR Code', 'sections' => ['link']],
        'statistics' => ['title' => 'Referral Statistics', 'sections' => ['stats']],
        'users' => ['title' => 'Active Users', 'sections' => ['stats', 'users']],
        'commission' => ['title' => 'Commission Overview', 'sections' => ['commission']],
        'earnings' => ['title' => 'Earnings Chart', 'sections' => ['earnings']],
    ];

    public function __construct(private readonly ReferralCenterPageService $pages) {}

    public function center(Request $request): View
    {
        return $this->render($request, 'center');
    }

    public function link(Request $request): View
    {
        return $this->render($request, 'link');
    }

    public function qr(Request $request): View
    {
        return $this->render($request, 'qr');
    }

    public function statistics(Request $request): View
    {
        return $this->render($request, 'statistics');
    }

    public function users(Request $request): View
    {
        return $this->render($request, 'users');
    }

    public function commission(Request $request): View
    {
        return $this->render($request, 'commission');
    }

    public function earnings(Request $request): View
    {
        return $this->render($request, 'earnings');
    }

    private function render(Request $request, string $page): View
    {
        /** @var User $member */
        $member = $request->user();
        $spec = self::PAGES[$page];

        $payload = $this->pages->payload(
            $member,
            ReferralCenterPageQuery::fromRequest($request, earningsPage: $page === 'earnings'),
            $spec['sections'],
        );

        return view((string) config('referral_center.host_view', 'player.referral.host'), [
            'referral' => $payload,
            'referralPage' => 'player.referral.'.$page.'-content',
            'pageTitle' => $spec['title'],
        ]);
    }
}
