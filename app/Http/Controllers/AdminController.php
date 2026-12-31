<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Support\SecurityAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AdminController extends Controller
{
    public function index()
    {
        $admins = Admin::all();

        return Inertia::render('admin/administradoresLayout', ['admins' => $admins]);
    }

    public function create()
    {
        return Inertia::render('admin/login');
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:admins,name',
            'password' => 'required|string|min:8',
        ]);

        Admin::create([
            'name' => $request->name,
            'password' => Hash::make($request->password),
        ]);
    }

    public function edit(Admin $admin)
    {
        return Inertia::render('Admin/Admins/Edit', ['admin' => $admin]);
    }

    public function update(Request $request, $id)
    {
        $admin = Admin::findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('admins', 'name')->ignore($admin->id)],
            'password' => 'sometimes|nullable|string|min:8',
        ]);

        $admin->name = $data['name'];
        $passwordChanged = isset($data['password']);
        if ($passwordChanged) {
            $admin->password = Hash::make($data['password']);
        }
        $changedFields = array_keys($admin->getDirty());
        $admin->save();
        if ($passwordChanged) {
            SecurityAudit::record('admin.password.changed', $request, [
                'target_type' => 'admin', 'target_id' => $admin->id,
                'changed_fields' => $changedFields, 'outcome' => 'success',
            ]);
        }

        return back()->with('success', 'Administrador actualizado correctamente.');
    }

    public function destroy($id)
    {
        $admin = Admin::findOrFail($id);
        $admin->delete();
    }
}
