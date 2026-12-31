<?php

namespace App\Http\Controllers;

use App\Models\ComercioExterior;
use App\Support\MediaUploadRules;
use App\Support\SecurityAudit;
use Illuminate\Http\Request;

class ComercioExteriorController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $comercio = ComercioExterior::first();
        return inertia('admin/comercioExterior', ['banner' => $comercio]);
    }



    public function update(Request $request)
    {
        $data = $request->validate([
            'title_seccion_uno_es' => 'nullable|string|max:255',
            'title_seccion_uno_en' => 'nullable|string|max:255',
            'text_seccion_uno_es' => 'nullable|string',
            'text_seccion_uno_en' => 'nullable|string',

            'title_seccion_dos_es' => 'nullable|string|max:255',
            'title_seccion_dos_en' => 'nullable|string|max:255',
            'text_seccion_dos_es' => 'nullable|string',
            'text_seccion_dos_en' => 'nullable|string',
            'image_seccion_dos' => MediaUploadRules::image(),

            'title_seccion_tres_es' => 'nullable|string|max:255',
            'title_seccion_tres_en' => 'nullable|string|max:255',
            'text_seccion_tres_es' => 'nullable|string',
            'text_seccion_tres_en' => 'nullable|string',
            'image_seccion_tres' => MediaUploadRules::image(),
            'image_seccion_tres_dos' => MediaUploadRules::image(),
            'image_seccion_tres_tres' => MediaUploadRules::image(),
        ]);

        foreach (['image_seccion_dos', 'image_seccion_tres', 'image_seccion_tres_dos', 'image_seccion_tres_tres'] as $field) {
            MediaUploadRules::rejectIncidentFile($request->file($field), $field);
        }

        if ($request->hasFile('image_seccion_dos')) {
            $data['image_seccion_dos'] = $request->file('image_seccion_dos')->store('images', 'public');
        }

        if ($request->hasFile('image_seccion_tres')) {
            $data['image_seccion_tres'] = $request->file('image_seccion_tres')->store('images', 'public');
        }

        if ($request->hasFile('image_seccion_tres_dos')) {
            $data['image_seccion_tres_dos'] = $request->file('image_seccion_tres_dos')->store('images', 'public');
        }

        if ($request->hasFile('image_seccion_tres_tres')) {
            $data['image_seccion_tres_tres'] = $request->file('image_seccion_tres_tres')->store('images', 'public');
        }

        ComercioExterior::updateOrCreate(['id' => 1], $data);
        SecurityAudit::record('commerce.updated', $request, ['target_type' => 'comercio_exterior', 'target_id' => 1, 'changed_fields' => array_keys($data), 'outcome' => 'success']);

        return redirect()->back()->with('success', 'Comercio Exterior actualizado correctamente.');
    }
}
