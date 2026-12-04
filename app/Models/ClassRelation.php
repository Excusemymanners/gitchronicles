<?php

namespace App\Models;

use Database\Factories\ClassRelationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fact about how a class fits with the others, as written in the code: "TaskService creates TaskItem"
 * (class_name, kind, name) at a line of a file. App\Analysis\ClassGraph resolves the names to classes.
 */
#[Fillable(['repository_id', 'repository_file_id', 'class_name', 'kind', 'name', 'line'])]
#[WithoutTimestamps]
class ClassRelation extends Model
{
    /** @use HasFactory<ClassRelationFactory> */
    use HasFactory;

    /**
     * The kinds of facts, from the strongest connection to the weakest; "method" names a public method.
     */
    public const KINDS = ['extends', 'implements', 'inherits', 'includes', 'creates', 'uses', 'method'];

    /**
     * The repository this fact belongs to.
     *
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * The file in which the fact is written.
     *
     * @return BelongsTo<RepositoryFile, $this>
     */
    public function repositoryFile(): BelongsTo
    {
        return $this->belongsTo(RepositoryFile::class);
    }
}
