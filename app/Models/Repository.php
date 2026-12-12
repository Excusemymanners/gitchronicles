<?php

namespace App\Models;

use App\Enums\MediaKind;
use App\Enums\MediaLanguage;
use App\Enums\ProcessingRunStatus;
use App\Enums\RepositoryStatus;
use App\Search\CodeSearch;
use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A public GitHub repository: one record per repository (the URL is unique),
 * visible to everyone, with or without an account.
 *
 * `user_id` is the user who added it. It is not fillable, so a request can never
 * choose it: the code sets it through the relationship ($user->repositories()->create()).
 *
 * `last_sha` is the last processed commit: the clone job fills it (Faza 3)
 * and the incremental update starts from it (Faza 9).
 *
 * The code analysis (Faza 5) fills files, modules and moduleDependencies, plus `analyzed_at`
 * and a short `description` taken from the README.
 *
 * The clone lives in storage/app/private/repositories/{id} and is deleted together with the record.
 * So is the search index of its code (Faza 8, CodeSearch::forget()).
 *
 * Its pages are addressed by "owner/name" (/repositories/heygen-com/hyperframes), not by the id: getRouteKey()
 * and resolveRouteBinding(). The old numeric addresses redirect (RedirectNumericRepositoryUrls).
 */
#[Fillable([
    'url', 'owner', 'name', 'description', 'status', 'default_branch', 'last_sha', 'error',
    'cloned_at', 'analyzed_at', 'documented_at',
])]
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use HasFactory;

    /**
     * The {repository} of a route: "owner/name" as on GitHub (one slash, so the parameter spans two segments).
     * Owner: GitHub's username characters; name: letters, digits, ".", "_" and "-" (see GitHubUrl).
     */
    public const ROUTE_PATTERN = '[A-Za-z0-9-]{1,39}/[A-Za-z0-9._-]{1,100}';

    /**
     * Delete the clone, the search index of its code and the presentation media together with the
     * repository, whoever deletes it.
     */
    protected static function booted(): void
    {
        static::deleted(function (Repository $repository): void {
            Storage::disk('local')->deleteDirectory($repository->cloneDirectory());
            Storage::disk('local')->delete($repository->analysisCacheFile());
            Storage::disk('local')->deleteDirectory($repository->mediaDirectory());

            app(CodeSearch::class)->forget($repository);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RepositoryStatus::class,
            'cloned_at' => 'datetime',
            'analyzed_at' => 'datetime',
            'documented_at' => 'datetime',
        ];
    }

    /**
     * The user who added the repository: null when that user deleted their account.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Every execution of the processing pipeline for this repository.
     *
     * @return HasMany<ProcessingRun, $this>
     */
    public function processingRuns(): HasMany
    {
        return $this->hasMany(ProcessingRun::class);
    }

    /**
     * The files read by the last code analysis (AnalyzeRepository).
     *
     * @return HasMany<RepositoryFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(RepositoryFile::class);
    }

    /**
     * The modules (folders that group the files) found by the last code analysis.
     *
     * @return HasMany<Module, $this>
     */
    public function modules(): HasMany
    {
        return $this->hasMany(Module::class);
    }

    /**
     * The dependency graph between modules: which module imports which.
     *
     * @return HasMany<ModuleDependency, $this>
     */
    public function moduleDependencies(): HasMany
    {
        return $this->hasMany(ModuleDependency::class);
    }

    /**
     * The connections the import lines do not show (routes, dispatched jobs, rendered pages, programs started,
     * services called, ...), found by App\Analysis\LinkScanner at every analysis.
     *
     * @return HasMany<CodeLink, $this>
     */
    public function codeLinks(): HasMany
    {
        return $this->hasMany(CodeLink::class);
    }

    /**
     * How the classes fit together, as the code analyzer read it (resolved by App\Analysis\ClassGraph).
     *
     * @return HasMany<ClassRelation, $this>
     */
    public function classRelations(): HasMany
    {
        return $this->hasMany(ClassRelation::class);
    }

    /**
     * The commits imported from the clone's git history (ImportCommits).
     *
     * @return HasMany<Commit, $this>
     */
    public function commits(): HasMany
    {
        return $this->hasMany(Commit::class);
    }

    /**
     * The architecture diagrams and the „Cum funcționează” flows (Faza 7, BuildDiagrams).
     * chaperone() gives every loaded diagram this repository back, without another query.
     *
     * @return HasMany<Diagram, $this>
     */
    public function diagrams(): HasMany
    {
        return $this->hasMany(Diagram::class)->chaperone();
    }

    /**
     * Every version the diagrams ever had, oldest first (the time travel of Faza 9, DiagramHistory).
     *
     * @return HasMany<DiagramVersion, $this>
     */
    public function diagramVersions(): HasMany
    {
        return $this->hasMany(DiagramVersion::class)->orderBy('id');
    }

    /**
     * The pieces of code the assistant searches and cites, written by the last IndexCode step (Faza 8).
     *
     * @return HasMany<CodeChunk, $this>
     */
    public function codeChunks(): HasMany
    {
        return $this->hasMany(CodeChunk::class);
    }

    /**
     * The presentation video (one row per language) and the slides (one row).
     *
     * @return HasMany<MediaAsset, $this>
     */
    public function mediaAssets(): HasMany
    {
        return $this->hasMany(MediaAsset::class);
    }

    /**
     * The „Consultanță” reports, one per analyzed commit (only the newest few are kept).
     *
     * @return HasMany<ConsultingReport, $this>
     */
    public function consultingReports(): HasMany
    {
        return $this->hasMany(ConsultingReport::class);
    }

    /**
     * The video of this repository in one language: the saved row, or a new one (not saved yet).
     */
    public function videoAsset(MediaLanguage $language): MediaAsset
    {
        return $this->mediaAssets()->firstOrNew(['kind' => MediaKind::Video, 'language' => $language]);
    }

    /**
     * The slides of this repository: the saved row (whatever language the deck was written in), or a new
     * one (not saved yet).
     */
    public function slidesAsset(): MediaAsset
    {
        return $this->mediaAssets()->firstOrNew(['kind' => MediaKind::Slides]);
    }

    /**
     * Whether a pipeline run for this repository has started and not finished yet.
     * A second run must wait: two clones in the same folder would break each other.
     */
    public function isBeingProcessed(): bool
    {
        return $this->processingRuns()->where('status', ProcessingRunStatus::Running)->exists();
    }

    /**
     * The newest run that processed the repository to the end. Its commit (to_sha) is where the next
     * incremental update starts from: everything up to it is fully documented.
     */
    public function lastSuccessfulRun(): ?ProcessingRun
    {
        return $this->processingRuns()
            ->where('status', ProcessingRunStatus::Succeeded)
            ->whereNotNull('to_sha')
            ->latest('id')
            ->first();
    }

    /**
     * The repository's part of its page addresses: "owner/name", as GitHub writes it
     * (/repositories/heygen-com/hyperframes/timeline). route('repositories.x', $repository) uses it.
     */
    public function getRouteKey(): string
    {
        return "{$this->owner}/{$this->name}";
    }

    /**
     * The {repository} of a route ("owner/name", see ROUTE_PATTERN). Another bound field keeps the default lookup.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        if ($field !== null) {
            return parent::resolveRouteBinding($value, $field);
        }

        return static::findBySlug((string) $value);
    }

    /**
     * The repository of an address "owner/name", in any case (GitHub ignores case too).
     *
     * The canonical URL (unique, lowercase) finds it through its index. owner and name come from that URL, so they are
     * unique too; a row whose URL is not canonical is still found by its owner and name, and if two rows ever share
     * them, the oldest one (the lowest id) wins, so an address always opens the same page.
     */
    public static function findBySlug(string $slug): ?self
    {
        if (preg_match('~\A'.self::ROUTE_PATTERN.'\z~', $slug) !== 1) {
            return null;
        }

        [$owner, $name] = explode('/', Str::lower($slug), 2);

        return static::firstWhere('url', "https://github.com/{$owner}/{$name}")
            ?? static::query()
                ->whereRaw('lower(owner) = ?', [$owner])
                ->whereRaw('lower(name) = ?', [$name])
                ->orderBy('id')
                ->first();
    }

    /**
     * The file in which the code analyzer remembers what it parsed (analyzer/analyze.py --cache),
     * relative to the "local" disk. It is deleted together with the repository.
     */
    public function analysisCacheFile(): string
    {
        return "analysis-cache/{$this->id}.json";
    }

    /**
     * The folder of the clone, relative to the "local" disk (storage/app/private).
     */
    public function cloneDirectory(): string
    {
        return "repositories/{$this->id}";
    }

    /**
     * The folder of the presentation video and slides, relative to the "local" disk (storage/app/private).
     */
    public function mediaDirectory(): string
    {
        return "media/{$this->id}";
    }

    /**
     * The absolute path of the clone, the one git and the analyzer work in.
     */
    public function clonePath(): string
    {
        return Storage::disk('local')->path($this->cloneDirectory());
    }
}
