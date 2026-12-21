<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\GiftCardCategory;
use App\Services\UploadService;
use Illuminate\Http\Request;

class GiftCardCategoryController extends Controller
{
    protected UploadService $uploadService;

    public function __construct(UploadService $uploadService)
    {
        $this->uploadService = $uploadService;
    }

    public function index()
    {
        $categories = GiftCardCategory::all();
        return view('dashboard.giftCard.category-index', compact('categories'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:gift_card_categories,name',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'status' => 'nullable|in:active,inactive',
        ]);

        if ($request->hasFile('logo')) {
            $uploaded = $this->uploadService->processSingleImageUpload(['image' => $request->file('logo')]);
            $data['logo_path'] = $uploaded['path'];
        }

        GiftCardCategory::create([
            'name' => $data['name'],
            'logo_path' => $data['logo_path'] ?? null,
            'status' => $data['status'] ?? 'active',
        ]);

        return redirect()->back()->with('success', 'Gift card category created successfully.');
    }

    public function update(Request $request, GiftCardCategory $category)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255|unique:gift_card_categories,name,' . $category->id,
            'logo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'status' => 'nullable|in:active,inactive',
        ]);

        if ($request->hasFile('logo')) {
            $uploaded = $this->uploadService->processSingleImageUpload(['image' => $request->file('logo')]);
            $data['logo_path'] = $uploaded['path'];
        }

        $category->update([
            'name' => $data['name'] ?? $category->name,
            'logo_path' => $data['logo_path'] ?? $category->logo_path,
            'status' => $data['status'] ?? $category->status,
        ]);

        return redirect()->back()->with('success', 'Gift card category updated successfully.');
    }

    public function destroy(GiftCardCategory $category)
    {
        $category->delete();
        return redirect()->back()->with('success', 'Gift card category deleted successfully.');
    }
}
