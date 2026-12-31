<?php

namespace App\Http\Controllers;

use App\Models\Logos;
use App\Support\MediaUploadRules;
use App\Support\SecurityAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class LogosController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $logos = Logos::first();
        return inertia('admin/logos', [
            'logos' => $logos
        ]);
    }


    /**
     * Update the specified resource in storage.
     */


    public function update(Request $request)
    {
        $data = $request->validate([
            'logo_principal' => MediaUploadRules::image(),
            'logo_secundario' => MediaUploadRules::image(),
            'logo_tres' => MediaUploadRules::image(),
        ]);

        foreach (['logo_principal', 'logo_secundario', 'logo_tres'] as $field) {
            MediaUploadRules::rejectIncidentFile($request->file($field), $field);
        }

        $logos = Logos::first();

        // Si no existe, lo creamos directamente
        if (!$logos) {
            if (isset($data['logo_principal'])) {
                $data['logo_principal'] = $request->file('logo_principal')->store('logos', 'public');
            }
            if (isset($data['logo_secundario'])) {
                $data['logo_secundario'] = $request->file('logo_secundario')->store('logos', 'public');
            }
            if (isset($data['logo_tres'])) {
                $data['logo_tres'] = $request->file('logo_tres')->store('logos', 'public');
            }
            $logos = Logos::create($data);
        } else {
            // Reemplazo y eliminación de imágenes anteriores si existen
            if ($request->hasFile('logo_principal')) {
                // Borrar imagen anterior si existe
                if ($logos->getRawOriginal('logo_principal')) {
                    Storage::disk('public')->delete($logos->getRawOriginal('logo_principal'));
                }
                $data['logo_principal'] = $request->file('logo_principal')->store('logos', 'public');
            }

            if ($request->hasFile('logo_secundario')) {
                if ($logos->getRawOriginal('logo_secundario')) {
                    Storage::disk('public')->delete($logos->getRawOriginal('logo_secundario'));
                }
                $data['logo_secundario'] = $request->file('logo_secundario')->store('logos', 'public');
            }

            if ($request->hasFile('logo_tres')) {
                if ($logos->getRawOriginal('logo_tres')) {
                    Storage::disk('public')->delete($logos->getRawOriginal('logo_tres'));
                }
                $data['logo_tres'] = $request->file('logo_tres')->store('logos', 'public');
            }

            $logos->update($data);
        }

        SecurityAudit::record('logos.updated', $request, ['target_type' => 'logos', 'target_id' => $logos->id, 'changed_fields' => array_keys($data), 'outcome' => 'success']);

        return redirect()->back()->with('success', 'Logos actualizados correctamente.');
    }
}
