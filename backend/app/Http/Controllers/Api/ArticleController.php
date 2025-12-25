<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class ArticleController extends Controller
{
    /**
     * Display a listing of the resource with pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = $request->get('per_page', 15);
        $perPage = min(max(1, (int) $perPage), 100); // Limit between 1 and 100

        $articles = Article::orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json([
            'data' => $articles->items(),
            'meta' => [
                'current_page' => $articles->currentPage(),
                'last_page' => $articles->lastPage(),
                'per_page' => $articles->perPage(),
                'total' => $articles->total(),
            ],
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'title' => 'required|string|max:255',
                'content' => 'required|string',
                'source_url' => 'nullable|url|unique:articles,source_url',
                'is_generated' => 'boolean',
                'references' => 'nullable|array',
            ]);

            $article = Article::create([
                'title' => $validated['title'],
                'slug' => Article::generateSlug($validated['title']),
                'content' => $validated['content'],
                'source_url' => $validated['source_url'] ?? null,
                'is_generated' => $validated['is_generated'] ?? false,
                'references' => $validated['references'] ?? null,
            ]);

            return response()->json([
                'data' => $article,
                'message' => 'Article created successfully',
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to create article',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id): JsonResponse
    {
        $article = Article::find($id);

        if (!$article) {
            return response()->json([
                'message' => 'Article not found',
            ], 404);
        }

        return response()->json([
            'data' => $article,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $article = Article::find($id);

        if (!$article) {
            return response()->json([
                'message' => 'Article not found',
            ], 404);
        }

        try {
            $validated = $request->validate([
                'title' => 'sometimes|string|max:255',
                'content' => 'sometimes|string',
                'source_url' => 'sometimes|url|unique:articles,source_url,' . $id,
                'is_generated' => 'sometimes|boolean',
                'references' => 'nullable|array',
            ]);

            // Regenerate slug if title changed
            if (isset($validated['title']) && $validated['title'] !== $article->title) {
                $validated['slug'] = Article::generateSlug($validated['title']);
            }

            $article->update($validated);

            return response()->json([
                'data' => $article->fresh(),
                'message' => 'Article updated successfully',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to update article',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id): JsonResponse
    {
        $article = Article::find($id);

        if (!$article) {
            return response()->json([
                'message' => 'Article not found',
            ], 404);
        }

        try {
            $article->delete();

            return response()->json([
                'message' => 'Article deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to delete article',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
