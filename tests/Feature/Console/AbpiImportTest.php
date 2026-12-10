<?php

namespace Tests\Feature\Console;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use App\Models\User;
use App\Partners\Abpi\AbpiSurveyConverter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

/**
 * abpi:import loads the ABPI cohort and biobank survey spreadsheet. Every row
 * here is fictional; the real survey is confidential and embargoed until
 * 2027-01-11, so the command imports drafts unless told to publish.
 */
class AbpiImportTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private Team $team;
    private User $user;
    private string $dir;

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->disableObservers();

        $this->team = Team::first();
        $this->user = User::first();
        $this->dir = sys_get_temp_dir() . '/abpi-import-' . uniqid();
        mkdir($this->dir);
    }

    public function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function row(string $name, array $overrides = []): array
    {
        $row = array_fill_keys(array_keys(AbpiSurveyConverter::COLUMNS), 'Information not available');

        return array_merge($row, [
            'Name of resource' => $name,
            'Resource contact' => 'contact@example.com',
            'Funding source type' => 'Public',
            'Pharmaceutical industry accessibility' => 'Yes',
            'Links' => 'https://example.com/' . rawurlencode($name),
        ], $overrides);
    }

    /** Writes rows the way the survey lays them out: section titles, headers, data. */
    private function spreadsheet(array $rows): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Overview');
        $sheet->setCellValue('A1', 'Fictional overview');

        $mapping = $book->createSheet()->setTitle('Cohort & Biobank Mapping');
        $mapping->setCellValue('A1', 'Identification');
        $mapping->fromArray(array_keys(AbpiSurveyConverter::COLUMNS), null, 'A2');
        $mapping->fromArray(array_map('array_values', $rows), null, 'A3');

        $path = "{$this->dir}/survey.xlsx";
        (new Xlsx($book))->save($path);

        return $path;
    }

    private function import(string $path, array $options = []): int
    {
        return $this->artisan('abpi:import', array_merge([
            'file' => $path,
            '--team' => $this->team->id,
            '--user' => $this->user->id,
        ], $options))->run();
    }

    private function abpiDatasets()
    {
        return Dataset::where('partner_context', 'ABPI')->where('team_id', $this->team->id)->get();
    }

    public function test_imports_each_row_as_an_abpi_draft_owned_by_the_team(): void
    {
        $exit = $this->import($this->spreadsheet([$this->row('Example Biobank A'), $this->row('Example Cohort B')]));

        $this->assertSame(0, $exit);
        $datasets = $this->abpiDatasets();
        $this->assertCount(2, $datasets);
        $this->assertSame([Dataset::STATUS_DRAFT], $datasets->pluck('status')->unique()->values()->all());

        $call = end($this->traserCalls);
        $this->assertSame(['ABPI', '1.0.0', 'GWDM', '2.3'], [
            $call['inputSchema'], $call['inputVersion'], $call['outputSchema'], $call['outputVersion'],
        ]);
        $this->assertSame('Example Cohort B', $call['payload']['metadata']['identification']['name']);

        $version = DatasetVersion::where('dataset_id', $datasets->first()->id)->firstOrFail();
        $this->assertSame('ABPI', $version->source_schema_model);
    }

    public function test_publishes_only_when_asked(): void
    {
        $this->import($this->spreadsheet([$this->row('Example Biobank A')]), ['--publish' => true]);

        $this->assertSame(Dataset::STATUS_ACTIVE, $this->abpiDatasets()->first()->status);
    }

    public function test_running_again_skips_rows_already_imported(): void
    {
        $path = $this->spreadsheet([$this->row('Example Biobank A')]);
        $this->import($path);
        $this->import($path);

        $this->assertCount(1, $this->abpiDatasets());
    }

    public function test_a_deleted_dataset_is_imported_again_so_a_new_survey_can_replace_the_old(): void
    {
        $path = $this->spreadsheet([$this->row('Example Biobank A')]);
        $this->import($path);
        $old = $this->abpiDatasets()->first();
        $old->delete();

        $exit = $this->import($path);

        $this->assertSame(0, $exit);
        $datasets = $this->abpiDatasets();
        $this->assertCount(1, $datasets);
        $this->assertNotSame($old->id, $datasets->first()->id);
        $this->assertSame($old->pid, $datasets->first()->pid);
    }

    public function test_links_rows_to_existing_gateway_datasets(): void
    {
        $existing = Dataset::where('partner_context', 'HDRUK')->firstOrFail();
        $links = "{$this->dir}/links.csv";
        file_put_contents($links, "name,dataset_id\nExample Biobank A,{$existing->id}\n");

        $this->import($this->spreadsheet([$this->row('Example Biobank A')]), ['--links' => $links]);

        $linked = end($this->traserCalls)['payload']['extra']['linkedDatasets'];
        $this->assertCount(1, $linked);
        $this->assertSame($existing->pid, $linked[0]['pid']);
        $this->assertStringEndsWith("/en/dataset/{$existing->id}", $linked[0]['url']);
    }

    public function test_a_link_to_an_unknown_name_fails_before_importing_anything(): void
    {
        $links = "{$this->dir}/links.csv";
        file_put_contents($links, "name,dataset_id\nNo Such Biobank,1\n");

        $exit = $this->import($this->spreadsheet([$this->row('Example Biobank A')]), ['--links' => $links]);

        $this->assertSame(1, $exit);
        $this->assertCount(0, $this->abpiDatasets());
    }

    public function test_dry_run_converts_but_writes_nothing(): void
    {
        $exit = $this->import($this->spreadsheet([$this->row('Example Biobank A')]), ['--dry-run' => true]);

        $this->assertSame(0, $exit);
        $this->assertCount(0, $this->abpiDatasets());
        $this->assertSame([], $this->traserCalls);
    }

    public function test_a_bad_row_is_reported_and_the_rest_are_imported(): void
    {
        $exit = $this->import($this->spreadsheet([
            $this->row('Example Biobank A', ['Funding source type' => 'Lottery']),
            $this->row('Example Cohort B'),
        ]));

        $this->assertSame(1, $exit);
        $this->assertCount(1, $this->abpiDatasets());
        $this->assertSame(
            ['Example Cohort B'],
            array_map(fn ($call) => $call['payload']['metadata']['identification']['name'], $this->traserCalls)
        );
    }

    public function test_duplicate_names_are_rejected(): void
    {
        $exit = $this->import($this->spreadsheet([$this->row('Example Biobank A'), $this->row('Example Biobank A')]));

        $this->assertSame(1, $exit);
        $this->assertCount(0, $this->abpiDatasets());
    }
}
