<?php

/**
 * Potts Recent Changes for webtrees 2.2.x.
 *
 * A manager-only dashboard block showing recent record changes in a readable format.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\RequestHandlers\PendingChanges;
use Fisharebest\Webtrees\Http\RequestHandlers\PendingChangesLogPage;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleBlockInterface;
use Fisharebest\Webtrees\Module\ModuleBlockTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Illuminate\Support\Str;
use Psr\Http\Message\ServerRequestInterface;

return new class extends AbstractModule implements ModuleCustomInterface, ModuleBlockInterface {
    use ModuleCustomTrait;
    use ModuleBlockTrait;

    private const VERSION = '0.1.1';

    protected int $access_level = Auth::PRIV_NONE;

    private const DEFAULT_DAYS = '30';
    private const DEFAULT_LIMIT = '20';
    private const DEFAULT_ACCEPTED = '1';
    private const DEFAULT_PENDING = '1';
    private const DEFAULT_REJECTED = '0';
    private const DEFAULT_INCLUDE_SELF = '0';

    public function title(): string
    {
        return I18N::translate('Potts Recent Changes');
    }

    public function description(): string
    {
        return I18N::translate('A private, readable dashboard of recent record changes made by users.');
    }

    public function customModuleAuthorName(): string
    {
        return 'Jason Potts';
    }

    public function customModuleVersion(): string
    {
        return self::VERSION;
    }

    public function customModuleSupportUrl(): string
    {
        return 'https://github.com/PottsNet/potts-recent-changes/issues';
    }

    public function customModuleLatestVersionUrl(): string
    {
        return 'https://raw.githubusercontent.com/PottsNet/potts-recent-changes/main/latest-version.txt';
    }

    public function isEnabledByDefault(): bool
    {
        return false;
    }

    public function loadAjax(): bool
    {
        return false;
    }

    public function isUserBlock(): bool
    {
        return true;
    }

    public function isTreeBlock(): bool
    {
        return true;
    }

    /**
     * @param array<string,string> $config
     */
    public function getBlock(Tree $tree, int $block_id, string $context, array $config = []): string
    {
        // The change log contains private administrative information.
        if (!Auth::isManager($tree)) {
            return '';
        }

        $days = $this->clamp((int) $this->getBlockSetting($block_id, 'days', self::DEFAULT_DAYS), 1, 365);
        $limit = $this->clamp((int) $this->getBlockSetting($block_id, 'limit', self::DEFAULT_LIMIT), 5, 100);
        $include_self = $this->getBlockSetting($block_id, 'include_self', self::DEFAULT_INCLUDE_SELF) === '1';

        $statuses = [];
        if ($this->getBlockSetting($block_id, 'show_accepted', self::DEFAULT_ACCEPTED) === '1') {
            $statuses[] = 'accepted';
        }
        if ($this->getBlockSetting($block_id, 'show_pending', self::DEFAULT_PENDING) === '1') {
            $statuses[] = 'pending';
        }
        if ($this->getBlockSetting($block_id, 'show_rejected', self::DEFAULT_REJECTED) === '1') {
            $statuses[] = 'rejected';
        }
        if ($statuses === []) {
            $statuses = ['accepted'];
        }

        $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('P' . $days . 'D'))
            ->format('Y-m-d H:i:s');

        $query = DB::table('change')
            ->leftJoin('user', 'user.user_id', '=', 'change.user_id')
            ->where('change.gedcom_id', '=', $tree->id())
            ->where('change.change_time', '>=', $since)
            ->whereIn('change.status', $statuses)
            ->orderByDesc('change.change_id')
            ->limit($limit)
            ->select([
                'change.change_id',
                'change.xref',
                'change.old_gedcom',
                'change.new_gedcom',
                'change.change_time',
                'change.status',
                'change.user_id',
                'user.user_name',
                'user.real_name',
            ]);

        if (!$include_self) {
            $user_id = Auth::user()->id();
            $query->where(static function ($subquery) use ($user_id): void {
                $subquery
                    ->whereNull('change.user_id')
                    ->orWhere('change.user_id', '<>', $user_id);
            });
        }

        $rows = [];
        foreach ($query->get() as $change) {
            // Load the actual current record before examining uncached historical
            // snapshots. A factory make() with old GEDCOM can otherwise populate
            // the per-request current-record cache with historical content.
            $current = Registry::gedcomRecordFactory()->make($change->xref, $tree);
            $old = $this->snapshotRecord($change->xref, $tree, $change->old_gedcom);
            $new = $this->snapshotRecord($change->xref, $tree, $change->new_gedcom);
            $snapshot = $new ?? $old;

            if (!$snapshot instanceof GedcomRecord || !$snapshot->canShow()
                || ($change->old_gedcom !== '' && (!$old instanceof GedcomRecord || !$old->canShow()))
                || ($change->new_gedcom !== '' && (!$new instanceof GedcomRecord || !$new->canShow()))
                || ($current instanceof GedcomRecord && !$current->canShow())) {
                continue;
            }

            $name = $snapshot instanceof GedcomRecord
                ? trim(strip_tags($snapshot->fullName()))
                : $change->xref;

            if ($name === '') {
                $name = $change->xref;
            }

            $url = $current instanceof GedcomRecord ? $current->url() : '';
            $user_name = trim((string) ($change->user_name ?? ''));
            $real_name = trim((string) ($change->real_name ?? ''));

            $rows[] = [
                'id' => (string) $change->change_id,
                'xref' => (string) $change->xref,
                'name' => $name,
                'url' => $url,
                'status' => (string) $change->status,
                'status_label' => $this->statusLabel((string) $change->status),
                'user' => $real_name !== '' ? $real_name : ($user_name !== '' ? $user_name : I18N::translate('System')),
                'username' => $user_name,
                'time' => $this->formatChangeTime((string) $change->change_time),
                'summary' => $this->changeSummary((string) $change->old_gedcom, (string) $change->new_gedcom),
            ];
        }

        $content = $this->renderDashboard($tree, $block_id, $days, $limit, $include_self, $rows);

        if ($context === self::CONTEXT_EMBED) {
            return $content;
        }

        return view('modules/block-template', [
            'block' => Str::kebab($this->name()),
            'id' => $block_id,
            'config_url' => $this->configUrl($tree, $context, $block_id),
            'title' => I18N::translate('Recent changes by users'),
            'content' => $content,
        ]);
    }

    public function saveBlockConfiguration(ServerRequestInterface $request, int $block_id): void
    {
        $days = $this->clamp(Validator::parsedBody($request)->integer('days'), 1, 365);
        $limit = $this->clamp(Validator::parsedBody($request)->integer('limit'), 5, 100);

        $accepted = Validator::parsedBody($request)->boolean('show_accepted', false);
        $pending = Validator::parsedBody($request)->boolean('show_pending', false);
        $rejected = Validator::parsedBody($request)->boolean('show_rejected', false);

        // Never save a configuration that cannot display any records.
        if (!$accepted && !$pending && !$rejected) {
            $accepted = true;
        }

        $this->setBlockSetting($block_id, 'days', (string) $days);
        $this->setBlockSetting($block_id, 'limit', (string) $limit);
        $this->setBlockSetting($block_id, 'show_accepted', $accepted ? '1' : '0');
        $this->setBlockSetting($block_id, 'show_pending', $pending ? '1' : '0');
        $this->setBlockSetting($block_id, 'show_rejected', $rejected ? '1' : '0');
        $this->setBlockSetting(
            $block_id,
            'include_self',
            Validator::parsedBody($request)->boolean('include_self', false) ? '1' : '0'
        );
    }

    public function editBlockConfiguration(Tree $tree, int $block_id): string
    {
        $days = $this->clamp((int) $this->getBlockSetting($block_id, 'days', self::DEFAULT_DAYS), 1, 365);
        $limit = $this->clamp((int) $this->getBlockSetting($block_id, 'limit', self::DEFAULT_LIMIT), 5, 100);
        $accepted = $this->getBlockSetting($block_id, 'show_accepted', self::DEFAULT_ACCEPTED) === '1';
        $pending = $this->getBlockSetting($block_id, 'show_pending', self::DEFAULT_PENDING) === '1';
        $rejected = $this->getBlockSetting($block_id, 'show_rejected', self::DEFAULT_REJECTED) === '1';
        $include_self = $this->getBlockSetting($block_id, 'include_self', self::DEFAULT_INCLUDE_SELF) === '1';

        return '<div class="row g-3">'
            . '<div class="col-md-6"><label class="form-label" for="prc-days">' . e(I18N::translate('Number of days')) . '</label>'
            . '<input class="form-control" id="prc-days" name="days" type="number" min="1" max="365" value="' . $days . '"></div>'
            . '<div class="col-md-6"><label class="form-label" for="prc-limit">' . e(I18N::translate('Maximum changes to display')) . '</label>'
            . '<select class="form-select" id="prc-limit" name="limit">' . $this->limitOptions($limit) . '</select></div>'
            . '<div class="col-12"><fieldset><legend class="fs-6">' . e(I18N::translate('Change statuses')) . '</legend>'
            . $this->checkbox('show_accepted', I18N::translate('Accepted'), $accepted)
            . $this->checkbox('show_pending', I18N::translate('Pending'), $pending)
            . $this->checkbox('show_rejected', I18N::translate('Rejected'), $rejected)
            . '</fieldset></div>'
            . '<div class="col-12">'
            . $this->checkbox('include_self', I18N::translate('Include my own changes'), $include_self)
            . '<div class="form-text">' . e(I18N::translate('Leave this unticked to focus on changes made by other users.')) . '</div>'
            . '</div></div>';
    }

    /**
     * @param array<int,array<string,string>> $rows
     */
    private function renderDashboard(Tree $tree, int $block_id, int $days, int $limit, bool $include_self, array $rows): string
    {
        $id = 'potts-recent-changes-' . $block_id;
        $log_url = route(PendingChangesLogPage::class, ['tree' => $tree->name()]);
        $pending_url = route(PendingChanges::class, ['tree' => $tree->name()]);
        $pending_count = count(array_filter($rows, static fn (array $row): bool => $row['status'] === 'pending'));

        $html = '<div id="' . e($id) . '" class="prc-dashboard">';
        $html .= '<div class="prc-toolbar">';
        $html .= '<div><strong>' . e(I18N::translate('Showing the latest %s changes from the last %s days', I18N::number($limit), I18N::number($days))) . '</strong>';
        $html .= '<div class="small text-muted">' . e($include_self ? I18N::translate('Includes your own changes.') : I18N::translate('Your own changes are hidden.')) . '</div></div>';
        $html .= '<div class="prc-actions">';
        if ($pending_count > 0) {
            $html .= '<a class="btn btn-sm btn-warning" href="' . e($pending_url) . '">' . e(I18N::translate('Review pending changes')) . ' (' . $pending_count . ')</a>';
        }
        $html .= '<a class="btn btn-sm btn-secondary" href="' . e($log_url) . '">' . e(I18N::translate('Open full changes log')) . '</a>';
        $html .= '</div></div>';

        if ($rows === []) {
            $html .= '<div class="alert alert-info mb-0">' . e(I18N::translate('No matching changes were found.')) . '</div></div>';
            return $html . $this->dashboardStyles();
        }

        $html .= '<div class="prc-filters">'
            . '<label class="visually-hidden" for="' . e($id) . '-search">' . e(I18N::translate('Search changes')) . '</label>'
            . '<input id="' . e($id) . '-search" class="form-control form-control-sm prc-search" type="search" placeholder="' . e(I18N::translate('Search record, user or change')) . '">'
            . '<label class="visually-hidden" for="' . e($id) . '-status">' . e(I18N::translate('Status')) . '</label>'
            . '<select id="' . e($id) . '-status" class="form-select form-select-sm prc-status-filter">'
            . '<option value="">' . e(I18N::translate('All statuses')) . '</option>'
            . '<option value="pending">' . e(I18N::translate('Pending')) . '</option>'
            . '<option value="accepted">' . e(I18N::translate('Accepted')) . '</option>'
            . '<option value="rejected">' . e(I18N::translate('Rejected')) . '</option>'
            . '</select>'
            . '<span class="small text-muted prc-visible-count" aria-live="polite"></span>'
            . '</div>';

        $html .= '<div class="table-responsive"><table class="table table-sm align-middle prc-table">'
            . '<thead><tr><th>' . e(I18N::translate('Record')) . '</th><th>' . e(I18N::translate('What changed')) . '</th><th>' . e(I18N::translate('User')) . '</th><th>' . e(I18N::translate('When')) . '</th><th>' . e(I18N::translate('Status')) . '</th></tr></thead><tbody>';

        foreach ($rows as $row) {
            $search = strtolower($row['name'] . ' ' . $row['xref'] . ' ' . $row['summary'] . ' ' . $row['user'] . ' ' . $row['username']);
            $html .= '<tr class="prc-row" data-status="' . e($row['status']) . '" data-search="' . e($search) . '">';
            $html .= '<td data-label="' . e(I18N::translate('Record')) . '">';
            if ($row['url'] !== '') {
                $html .= '<a class="fw-semibold" href="' . e($row['url']) . '">' . e($row['name']) . '</a>';
            } else {
                $html .= '<span class="fw-semibold">' . e($row['name']) . '</span>';
            }
            $html .= '<div class="small text-muted">' . e($row['xref']) . '</div></td>';
            $html .= '<td data-label="' . e(I18N::translate('What changed')) . '">' . e($row['summary']) . '</td>';
            $html .= '<td data-label="' . e(I18N::translate('User')) . '">' . e($row['user']);
            if ($row['username'] !== '' && $row['username'] !== $row['user']) {
                $html .= '<div class="small text-muted">' . e($row['username']) . '</div>';
            }
            $html .= '</td>';
            $html .= '<td data-label="' . e(I18N::translate('When')) . '" class="text-nowrap">' . e($row['time']) . '</td>';
            $html .= '<td data-label="' . e(I18N::translate('Status')) . '"><span class="badge prc-status prc-status-' . e($row['status']) . '">' . e($row['status_label']) . '</span></td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table></div></div>';
        $html .= $this->dashboardStyles();
        $html .= $this->dashboardScript($id, count($rows));

        return $html;
    }

    private function dashboardStyles(): string
    {
        return <<<'HTML'
<style>
.prc-toolbar{display:flex;gap:1rem;justify-content:space-between;align-items:flex-start;margin-bottom:.85rem}.prc-actions{display:flex;gap:.5rem;flex-wrap:wrap;justify-content:flex-end}.prc-filters{display:grid;grid-template-columns:minmax(12rem,1fr) minmax(10rem,14rem) auto;gap:.5rem;align-items:center;margin-bottom:.75rem}.prc-table{margin-bottom:0}.prc-table th{white-space:nowrap}.prc-table td{vertical-align:top}.prc-status{font-weight:600}.prc-status-pending{background:#f0ad4e;color:#212529}.prc-status-accepted{background:#198754;color:#fff}.prc-status-rejected{background:#6c757d;color:#fff}.prc-row[hidden]{display:none!important}
@media (max-width:767.98px){.prc-toolbar{display:block}.prc-actions{justify-content:flex-start;margin-top:.65rem}.prc-filters{grid-template-columns:1fr}.prc-table thead{display:none}.prc-table,.prc-table tbody,.prc-table tr,.prc-table td{display:block;width:100%}.prc-table tr{border:1px solid var(--bs-border-color,#dee2e6);border-radius:.5rem;padding:.55rem .7rem;margin-bottom:.65rem}.prc-table td{border:0;padding:.22rem 0 .22rem 8.5rem;position:relative;min-height:1.7rem}.prc-table td::before{content:attr(data-label);position:absolute;left:0;top:.22rem;width:8rem;font-weight:600;color:var(--bs-secondary-color,#6c757d)}}
</style>
HTML;
    }

    private function dashboardScript(string $id, int $total): string
    {
        $json_id = json_encode($id, JSON_THROW_ON_ERROR);

        return '<script>(function(){const root=document.getElementById(' . $json_id . ');if(!root){return;}const search=root.querySelector(".prc-search");const status=root.querySelector(".prc-status-filter");const rows=Array.from(root.querySelectorAll(".prc-row"));const count=root.querySelector(".prc-visible-count");const apply=function(){const q=(search.value||"").toLowerCase().trim();const s=status.value||"";let visible=0;rows.forEach(function(row){const show=(!q||(row.dataset.search||"").includes(q))&&(!s||row.dataset.status===s);row.hidden=!show;if(show){visible++;}});count.textContent=visible+" of ' . $total . '";};search.addEventListener("input",apply);status.addEventListener("change",apply);apply();})();</script>';
    }

    /**
     * Construct a historical record without modifying webtrees' record cache.
     */
    private function snapshotRecord(string $xref, Tree $tree, string $gedcom): ?GedcomRecord
    {
        if (!preg_match('/^0(?: @[^@\r\n]+@)? ([A-Z_]+)(?:\r?\n|$)/', $gedcom, $match)) {
            return null;
        }

        return match ($match[1]) {
            'INDI' => Registry::individualFactory()->new($xref, $gedcom, null, $tree),
            'FAM' => Registry::familyFactory()->new($xref, $gedcom, null, $tree),
            'OBJE' => Registry::mediaFactory()->new($xref, $gedcom, null, $tree),
            'NOTE' => Registry::noteFactory()->new($xref, $gedcom, null, $tree),
            'SOUR' => Registry::sourceFactory()->new($xref, $gedcom, null, $tree),
            'REPO' => Registry::repositoryFactory()->new($xref, $gedcom, null, $tree),
            'SUBM' => Registry::submitterFactory()->new($xref, $gedcom, null, $tree),
            'SUBN' => Registry::submissionFactory()->new($xref, $gedcom, null, $tree),
            '_LOC' => Registry::locationFactory()->new($xref, $gedcom, null, $tree),
            'HEAD' => Registry::headerFactory()->new($xref, $gedcom, null, $tree),
            default => null,
        };
    }

    private function formatChangeTime(string $value): string
    {
        $utc = new DateTimeZone('UTC');
        $timezone = new DateTimeZone(Auth::user()->getPreference(UserInterface::PREF_TIME_ZONE, 'UTC'));
        $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $utc);

        if (!$time instanceof DateTimeImmutable) {
            return $value;
        }

        return $time->setTimezone($timezone)->format('j M Y, g:i a');
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => I18N::translate('Pending'),
            'rejected' => I18N::translate('Rejected'),
            default => I18N::translate('Accepted'),
        };
    }

    private function changeSummary(string $old_gedcom, string $new_gedcom): string
    {
        if ($old_gedcom === '' && $new_gedcom !== '') {
            return I18N::translate('Added a new record');
        }
        if ($old_gedcom !== '' && $new_gedcom === '') {
            return I18N::translate('Deleted the record');
        }

        $old_entries = $this->gedcomEntries($old_gedcom);
        $new_entries = $this->gedcomEntries($new_gedcom);
        $removed = $this->entryDifference($old_entries, $new_entries);
        $added = $this->entryDifference($new_entries, $old_entries);

        $messages = [];

        // Pair removed and added values that share the same GEDCOM path.
        foreach ($removed as $removed_index => $old_entry) {
            foreach ($added as $added_index => $new_entry) {
                if ($old_entry['path'] !== $new_entry['path']) {
                    continue;
                }

                $messages[] = $this->entryLabel($old_entry['path']) . ': '
                    . $this->shortValue($old_entry['value']) . ' → '
                    . $this->shortValue($new_entry['value']);
                unset($removed[$removed_index], $added[$added_index]);
                break;
            }
        }

        foreach ($added as $entry) {
            $messages[] = I18N::translate('Added') . ' ' . $this->entryLabel($entry['path'])
                . ($entry['value'] !== '' ? ': ' . $this->shortValue($entry['value']) : '');
        }
        foreach ($removed as $entry) {
            $messages[] = I18N::translate('Removed') . ' ' . $this->entryLabel($entry['path'])
                . ($entry['value'] !== '' ? ': ' . $this->shortValue($entry['value']) : '');
        }

        $messages = array_values(array_unique(array_filter($messages)));
        if ($messages === []) {
            return I18N::translate('Updated record details');
        }

        $extra = max(0, count($messages) - 3);
        $summary = implode('; ', array_slice($messages, 0, 3));

        if ($extra > 0) {
            $summary .= ' +' . I18N::number($extra) . ' ' . I18N::translate('more');
        }

        return $summary;
    }

    /**
     * @return array<int,array{path:string,value:string,key:string}>
     */
    private function gedcomEntries(string $gedcom): array
    {
        $entries = [];
        $stack = [];

        foreach (preg_split('/\R/', $gedcom) ?: [] as $line) {
            if (preg_match('/^(\d+)\s+(?:@[^@]+@\s+)?([A-Za-z0-9_]+)(?:\s+(.*))?$/', trim($line), $match) !== 1) {
                continue;
            }

            $level = (int) $match[1];
            $tag = strtoupper($match[2]);
            $value = trim((string) ($match[3] ?? ''));

            foreach (array_keys($stack) as $stack_level) {
                if ($stack_level >= $level) {
                    unset($stack[$stack_level]);
                }
            }
            $stack[$level] = $tag;

            if ($level === 0 || ($stack[1] ?? '') === 'CHAN') {
                continue;
            }

            // Empty structural rows are represented by their child values and add noise.
            if ($value === '') {
                continue;
            }

            ksort($stack);
            $path_parts = [];
            foreach ($stack as $stack_level => $stack_tag) {
                if ($stack_level > 0 && $stack_level <= $level) {
                    $path_parts[] = $stack_tag;
                }
            }

            $path = implode('>', $path_parts);
            $entries[] = [
                'path' => $path,
                'value' => $value,
                'key' => $path . "\0" . $value,
            ];
        }

        return $entries;
    }

    /**
     * @param array<int,array{path:string,value:string,key:string}> $left
     * @param array<int,array{path:string,value:string,key:string}> $right
     * @return array<int,array{path:string,value:string,key:string}>
     */
    private function entryDifference(array $left, array $right): array
    {
        $counts = [];
        foreach ($right as $entry) {
            $counts[$entry['key']] = ($counts[$entry['key']] ?? 0) + 1;
        }

        $difference = [];
        foreach ($left as $entry) {
            if (($counts[$entry['key']] ?? 0) > 0) {
                $counts[$entry['key']]--;
            } else {
                $difference[] = $entry;
            }
        }

        return $difference;
    }

    private function entryLabel(string $path): string
    {
        $parts = explode('>', $path);
        $top = $parts[0] ?? '';
        $leaf = $parts[count($parts) - 1] ?? $top;
        $top_label = $this->tagLabel($top);
        $leaf_label = $this->tagLabel($leaf);

        return $top === $leaf ? $top_label : $top_label . ' – ' . strtolower($leaf_label);
    }

    private function tagLabel(string $tag): string
    {
        $labels = [
            'NAME' => 'Name', 'SEX' => 'Sex', 'BIRT' => 'Birth', 'DEAT' => 'Death',
            'BURI' => 'Burial', 'CREM' => 'Cremation', 'CHR' => 'Christening', 'BAPM' => 'Baptism',
            'MARR' => 'Marriage', 'DIV' => 'Divorce', 'RESI' => 'Residence', 'CENS' => 'Census',
            'OCCU' => 'Occupation', 'EDUC' => 'Education', 'RELI' => 'Religion', 'TITL' => 'Title',
            'IMMI' => 'Immigration', 'EMIG' => 'Emigration', 'NATU' => 'Naturalisation',
            'WILL' => 'Will', 'PROB' => 'Probate', 'NOTE' => 'Note', 'SOUR' => 'Source',
            'PAGE' => 'Citation detail', 'DATA' => 'Source data', 'TEXT' => 'Text', 'OBJE' => 'Media',
            'FILE' => 'File', 'TITL' => 'Title', 'DATE' => 'Date', 'PLAC' => 'Place', 'ADDR' => 'Address',
            'TYPE' => 'Type', 'CAUS' => 'Cause', 'AGE' => 'Age', 'FAMC' => 'Child family',
            'FAMS' => 'Spouse family', 'ASSO' => 'Associate', 'RELA' => 'Relationship',
            '_TODO' => 'Research task', '_UID' => 'Unique identifier', 'REFN' => 'Reference number',
        ];

        return I18N::translate($labels[$tag] ?? str_replace('_', ' ', ucfirst(strtolower($tag))));
    }

    private function shortValue(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
        if (mb_strlen($value) <= 90) {
            return $value;
        }

        return mb_substr($value, 0, 87) . '…';
    }

    private function checkbox(string $name, string $label, bool $checked): string
    {
        return '<div class="form-check">'
            . '<input class="form-check-input" id="prc-' . e($name) . '" name="' . e($name) . '" type="checkbox" value="1"' . ($checked ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="prc-' . e($name) . '">' . e($label) . '</label>'
            . '</div>';
    }

    private function limitOptions(int $selected): string
    {
        $html = '';
        foreach ([10, 20, 30, 50, 100] as $limit) {
            $html .= '<option value="' . $limit . '"' . ($limit === $selected ? ' selected' : '') . '>' . $limit . '</option>';
        }

        return $html;
    }

    private function clamp(int $value, int $minimum, int $maximum): int
    {
        return max($minimum, min($maximum, $value));
    }
};
