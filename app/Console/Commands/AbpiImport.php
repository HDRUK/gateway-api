<?php

namespace App\Console\Commands;

use App\Enums\DatasetOrigin;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use App\Models\User;
use App\Partners\Abpi\AbpiSurveyConverter;
use App\Services\DatasetService;
use App\Services\Gwdm\SavedBy;
use App\Services\Gwdm\SourceSchema;
use Illuminate\Console\Command;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Ramsey\Uuid\Uuid;

/**
 * Loads the ABPI cohort and biobank survey spreadsheet (RAND Europe for ABPI)
 * as ABPI 1.0.0 records, translated by TRASER to GWDM 2.3 cohortBiobank
 * datasets with partner context ABPI, owned by the ABPI team.
 *
 * Imports drafts unless --publish is given. The survey is embargoed until
 * 2027-01-11, and an active ABPI dataset can be read by any caller sending
 * x-partner-context: ABPI, whether or not RenderSchemaABPI is on.
 *
 * Each row's pid is derived from its resource name, so a second run skips rows
 * already imported rather than duplicating them. It never updates them: to
 * load a new survey, delete the team's ABPI datasets and import again. A
 * deleted dataset doesn't count as imported, so its row comes back as a new
 * dataset with the same pid.
 *
 * --links takes a CSV of `name,dataset_id` pairing a resource name with the
 * existing Gateway dataset it describes (the "Also on the Gateway" link).
 */
class AbpiImport extends Command
{
    protected $signature = 'abpi:import
        {file : The survey .xlsx}
        {--team= : ID of the ABPI team that will own the datasets}
        {--user= : ID of the user recorded as saving them}
        {--links= : CSV of name,dataset_id linking rows to existing Gateway datasets}
        {--publish : Import as active rather than draft}
        {--dry-run : Convert and report without writing anything}';

    protected $description = 'Import the ABPI cohort and biobank survey spreadsheet';

    private const SHEET = 'Cohort & Biobank Mapping';
    private const HEADER_ROW = 2;
    private const PID_NAMESPACE = '6f1c2a8e-4b7d-5e39-9a10-3c2d8b7e5f41';

    public function handle(AbpiSurveyConverter $converter, DatasetService $datasets): int
    {
        $team = Team::find($this->option('team'));
        $user = User::find($this->option('user'));
        if (!$team || !$user) {
            $this->error('--team and --user must be the IDs of an existing team and user');

            return self::FAILURE;
        }

        try {
            $rows = $this->readRows($this->argument('file'));
            $links = $this->option('links') ? $this->readLinks($this->option('links'), $rows) : [];
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $now = now()->toIso8601ZuluString('millisecond');
        $failed = 0;
        $imported = 0;
        $skipped = 0;

        foreach ($rows as $line => $row) {
            $name = trim((string) $row['Name of resource']);
            $pid = Uuid::uuid5(self::PID_NAMESPACE, mb_strtolower($name))->toString();

            try {
                $record = $converter->convert($row, $pid, $now);
            } catch (InvalidArgumentException $e) {
                $this->error("Row {$line} ({$name}): {$e->getMessage()}");
                $failed++;
                continue;
            }

            if (Dataset::where('pid', $pid)->exists()) {
                $this->line("Row {$line} ({$name}): already imported, skipped");
                $skipped++;
                continue;
            }

            if ($this->option('dry-run')) {
                $imported++;
                continue;
            }

            $result = $datasets->create(
                input: [
                    'metadata' => ['metadata' => $record],
                    'status' => $this->option('publish') ? Dataset::STATUS_ACTIVE : Dataset::STATUS_DRAFT,
                    'user_id' => $user->id,
                    'team_id' => $team->id,
                    'pid' => $pid,
                    'create_origin' => Dataset::ORIGIN_API,
                ],
                team: $team,
                savedBy: SavedBy::person($user->id, DatasetOrigin::API),
                sourceSchema: SourceSchema::declared('ABPI', AbpiSurveyConverter::SCHEMA_VERSION),
                inputSchema: 'ABPI',
                inputVersion: AbpiSurveyConverter::SCHEMA_VERSION,
                targetGwdmVersion: '2.3',
                partnerContext: 'ABPI',
                extra: isset($links[$name]) ? ['linkedDatasets' => [$links[$name]]] : [],
            );

            if (!$result['translated']) {
                $this->error("Row {$line} ({$name}): TRASER rejected it: " . json_encode($result['response']['traser_message'] ?? null));
                $failed++;
                continue;
            }

            $imported++;
        }

        $verb = $this->option('dry-run') ? 'would import' : 'imported';
        $this->info("{$verb} {$imported}, skipped {$skipped}, failed {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, array<string, string>> spreadsheet line => header => cell
     */
    private function readRows(string $path): array
    {
        if (!is_readable($path)) {
            throw new InvalidArgumentException("Cannot read {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([self::SHEET]);
        $sheet = $reader->load($path)->getSheetByName(self::SHEET);
        if (!$sheet) {
            throw new InvalidArgumentException('No "' . self::SHEET . '" sheet in ' . $path);
        }

        $cells = $sheet->toArray(null, true, false, false);
        $headers = array_map(fn ($h) => trim((string) $h), $cells[self::HEADER_ROW - 1] ?? []);

        $rows = [];
        $names = [];
        foreach (array_slice($cells, self::HEADER_ROW, null, true) as $index => $values) {
            if (implode('', array_map(fn ($v) => trim((string) $v), $values)) === '') {
                continue;
            }
            $line = $index + 1;
            $row = array_combine($headers, array_map(fn ($v) => (string) $v, $values));
            $key = mb_strtolower(trim($row['Name of resource'] ?? ''));
            if ($key !== '' && isset($names[$key])) {
                throw new InvalidArgumentException("Rows {$names[$key]} and {$line} have the same name; resource names must be unique");
            }
            $names[$key] = $line;
            $rows[$line] = $row;
        }

        return $rows;
    }

    /**
     * @return array<string, array{pid: string, title: ?string, url: string}> resource name => linked dataset
     */
    private function readLinks(string $path, array $rows): array
    {
        if (!is_readable($path)) {
            throw new InvalidArgumentException("Cannot read {$path}");
        }

        $names = array_map(fn ($row) => trim((string) $row['Name of resource']), $rows);
        $handle = fopen($path, 'r');
        fgetcsv($handle);

        $links = [];
        while (($line = fgetcsv($handle)) !== false) {
            [$name, $datasetId] = array_map('trim', array_pad($line, 2, ''));
            if ($name === '') {
                continue;
            }
            if (!in_array($name, $names, true)) {
                throw new InvalidArgumentException("Links file names \"{$name}\", which is not a row in the spreadsheet");
            }
            $dataset = Dataset::find($datasetId);
            if (!$dataset) {
                throw new InvalidArgumentException("Links file points \"{$name}\" at dataset {$datasetId}, which does not exist");
            }
            $links[$name] = [
                'pid' => $dataset->pid,
                'title' => DatasetVersion::where('dataset_id', $dataset->id)->orderByDesc('version')->value('title'),
                'url' => config('gateway.gateway_url') . '/en/dataset/' . $dataset->id,
            ];
        }
        fclose($handle);

        return $links;
    }
}
