<?php

declare(strict_types=1);

namespace App\Domain\Trip\Controllers;

use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trip\Models\TripCategoryOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TripCategoryController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->payload(array_column(array_filter($this->options(), fn (array $row): bool => ! $row['archived']), 'name'));
    }

    public function catalog(): JsonResponse
    {
        return $this->payload($this->options());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:48']]);
        $name = Str::squish($validated['name']);
        $normalized = Str::lower($name);

        if ($name === '' || in_array($normalized, array_map(Str::lower(...), TripCategoryOption::DEFAULTS), true)) {
            throw ValidationException::withMessages(['name' => $name === '' ? 'Enter a category name.' : 'This category already exists.']);
        }

        $category = TripCategoryOption::query()->firstOrCreate(['normalized_name' => $normalized], ['name' => $name]);
        if (! $category->wasRecentlyCreated) {
            throw ValidationException::withMessages([
                'name' => $category->archived ? 'Restore this category from the archive.' : 'This category already exists.',
            ]);
        }

        return response()->json(['data' => ['name' => $category->name]], 201);
    }

    public function setArchived(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:48'],
            'archived' => ['required', 'boolean'],
        ]);
        $key = Str::lower(Str::squish($data['name']));
        $defaults = array_combine(array_map(Str::lower(...), TripCategoryOption::DEFAULTS), TripCategoryOption::DEFAULTS);
        $category = isset($defaults[$key])
            ? TripCategoryOption::query()->firstOrCreate(['normalized_name' => $key], ['name' => $defaults[$key]])
            : TripCategoryOption::query()->where('normalized_name', $key)->firstOrFail();
        $category->update(['archived' => $data['archived']]);

        return $this->payload(['name' => $category->name, 'archived' => $category->archived]);
    }

    /** @return list<array{name: string, archived: bool}> */
    private function options(): array
    {
        $rows = TripCategoryOption::query()->orderBy('name')->get()->keyBy('normalized_name');
        $options = [];
        foreach (TripCategoryOption::DEFAULTS as $name) {
            $options[] = ['name' => $name, 'archived' => $rows->pull(Str::lower($name))?->archived ?? false];
        }
        foreach ($rows as $row) {
            $options[] = ['name' => $row->name, 'archived' => $row->archived];
        }

        return $options;
    }
}
