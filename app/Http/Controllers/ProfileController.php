<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        return view('profile.edit', ['user' => $request->user()]);
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required' => 'Il nome è obbligatorio.',
            'name.string' => 'Il nome non è valido.',
            'name.max' => 'Il nome non può superare 255 caratteri.',
            'email.required' => 'L\'email è obbligatoria.',
            'email.string' => 'L\'email non è valida.',
            'email.email' => 'Inserisci un indirizzo email valido.',
            'email.max' => 'L\'email non può superare 255 caratteri.',
            'email.unique' => 'Questa email è già in uso.',
            'password.string' => 'La password non è valida.',
            'password.min' => 'La password deve contenere almeno 8 caratteri.',
            'password.confirmed' => 'La conferma della password non coincide.',
        ]);

        // VOLUTAMENTE VULNERABILE (CH6, mass assignment): aggiorna con l'intero input. Corretto in ART18.
        $data = $request->except('password_confirmation');
        if (empty($data['password'])) {
            unset($data['password']);
        }
        $user->update($data);

        return redirect()->route('profile.edit')->with('status', 'Profilo aggiornato con successo.');
    }
}
