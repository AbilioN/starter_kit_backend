<?php

namespace App\Application\UseCases\Menus;

use App\Application\Menus\MenuPhotoStore;
use App\Models\MenuOption;
use App\Models\MenuOptionPhoto;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A dish's photos (root docs/31 §3): up to six, in an order the tenant
 * sets, each a file on the public disk. Deleting a photo deletes its file;
 * retiring the dish touches neither.
 *
 * Adding locks the dish's row first, so two uploads at once cannot make a
 * seventh. Positions stay 0..n-1, each photo saved on its own so the audit
 * log sees every change.
 */
class ManageDishPhotosUseCase
{
    public function __construct(private MenuPhotoStore $store) {}

    public function add(MenuOption $option, UploadedFile $file): MenuOptionPhoto
    {
        $path = $this->store->put($file);

        try {
            return DB::transaction(function () use ($option, $path) {
                MenuOption::query()->whereKey($option->id)->lockForUpdate()->firstOrFail();
                $count = MenuOptionPhoto::query()->where('option_id', $option->id)->count();

                if ($count >= MenuOptionPhoto::MAX_PER_OPTION) {
                    throw ValidationException::withMessages(['photo' => __('menus.validation.too_many_photos', ['max' => MenuOptionPhoto::MAX_PER_OPTION])]);
                }

                return MenuOptionPhoto::create(['option_id' => $option->id, 'path' => $path, 'position' => $count]);
            });
        } catch (\Throwable $e) {
            // Nothing points at the file: it goes, whatever refused it.
            $this->store->delete($path);

            throw $e;
        }
    }

    /** Deletes the photo and its file; the dish's other photos close the gap. */
    public function remove(MenuOptionPhoto $photo): MenuOption
    {
        $option = $photo->option;

        DB::transaction(function () use ($photo, $option) {
            MenuOption::query()->whereKey($option->id)->lockForUpdate()->firstOrFail();
            $photo->delete();
            $this->renumber($this->photos($option));
        });

        $this->store->delete($photo->path);

        return $option;
    }

    /**
     * The photos named first, in that order, then the rest as they were.
     *
     * @param  array<int, string>  $ids
     */
    public function reorder(MenuOption $option, array $ids): void
    {
        DB::transaction(function () use ($option, $ids) {
            MenuOption::query()->whereKey($option->id)->lockForUpdate()->firstOrFail();
            $photos = $this->photos($option)->keyBy(fn (MenuOptionPhoto $p) => (string) $p->id);
            $ids = array_values(array_unique(array_map('strval', $ids)));

            if (array_diff($ids, $photos->keys()->all()) !== []) {
                throw ValidationException::withMessages(['ids' => __('menus.validation.unknown_photo')]);
            }

            $ordered = [
                ...array_map(fn (string $id) => $photos->get($id), $ids),
                ...$photos->except($ids)->values()->all(),
            ];

            $this->renumber(new Collection($ordered));
        });
    }

    /** @return Collection<int, MenuOptionPhoto> */
    public function photos(MenuOption $option): Collection
    {
        return MenuOptionPhoto::query()->where('option_id', $option->id)->orderBy('position')->orderBy('created_at')->get();
    }

    /** @param Collection<int, MenuOptionPhoto> $photos */
    private function renumber(Collection $photos): void
    {
        foreach ($photos->values() as $position => $photo) {
            if ($photo->position !== $position) {
                $photo->position = $position;
                $photo->save();
            }
        }
    }
}
