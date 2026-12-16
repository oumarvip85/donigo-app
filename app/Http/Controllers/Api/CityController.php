<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ville de l'utilisateur (expéditeur ou livreur), choisie dans la liste Paramètres → Localisation. Sert au déploiement des fonctions par ville. */
class CityController extends Controller
{
    public static function cities(): array
    {
        return array_values(array_filter((array) (Settings::get('localization')['cities'] ?? ['Abidjan'])));
    }

    public function update(Request $r)
    {
        $d = $r->validate(['city' => ['required', 'string', Rule::in(self::cities())]], ['city.in' => 'Choisissez une ville de la liste.']);
        $r->user()->forceFill(['city' => $d['city']])->save();

        return response()->json(['data' => ['city' => $d['city']]]);
    }
}
