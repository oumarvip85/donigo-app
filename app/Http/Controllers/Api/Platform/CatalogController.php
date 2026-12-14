<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Couriers;
use App\Domain\Marketplace;
use App\Http\Controllers\Controller;
use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\MinPriceRule;
use App\Models\VehicleType;
use App\Support\Platform;
use App\Support\Vehicles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** D51 : catalogue véhicules (avec image) et prix minimum par distance — super administrateur uniquement. */
class CatalogController extends Controller
{
    private const DOCS = ['identity', 'license', 'insurance', 'vehicle', 'selfie'];

    private function vehicleRow(VehicleType $v): array
    {
        return ['id' => $v->id, 'code' => $v->code, 'label' => $v->label, 'image_url' => $v->image_path ? Vehicles::imageUrl($v->code, $v->image_version) : null,
            'parcel_size' => $v->parcel_size, 'required_docs' => $v->required_docs ?: ['identity'], 'shipper_visible' => $v->shipper_visible, 'active' => $v->active, 'sort' => $v->sort,
            'couriers' => CourierProfile::where('vehicle', $v->code)->count()];
    }

    private function ruleRow(MinPriceRule $x): array
    {
        return ['id' => $x->id, 'from_km' => $x->from_km, 'to_km' => $x->to_km, 'price_xof' => $x->price_xof, 'vehicles' => array_values($x->vehicles ?? [])];
    }

    public function index()
    {
        return response()->json(['data' => [
            'vehicles' => VehicleType::orderBy('sort')->orderBy('id')->get()->map(fn ($v) => $this->vehicleRow($v)),
            'rules' => MinPriceRule::orderBy('from_km')->orderBy('id')->get()->map(fn ($x) => $this->ruleRow($x)),
            'global_min_price_xof' => (int) (Marketplace::cfg()['min_price_xof'] ?? 0),
            'doc_types' => Couriers::DOC_TYPES,
        ]]);
    }

    private function vehicleRules(Request $r, ?VehicleType $v): array
    {
        return $r->validate([
            'code' => $v ? 'prohibited' : ['required', 'string', 'max:30', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('vehicle_types', 'code')],
            'label' => ['required', 'string', 'max:60', Rule::unique('vehicle_types', 'label')->ignore($v?->id)],
            'image' => [$v && $v->image_path ? 'nullable' : 'required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:min_width=64,min_height=64,max_width=2048,max_height=2048'],
            'parcel_size' => 'required|in:small,medium,large',
            'required_docs' => 'required|array|min:1', 'required_docs.*' => Rule::in(self::DOCS),
            'shipper_visible' => 'required|boolean', 'active' => 'required|boolean', 'sort' => 'nullable|integer|min:0|max:9999',
        ], ['code.regex' => 'Lettres minuscules, chiffres et « _ », commençant par une lettre.', 'image.required' => 'Ajoutez une image du véhicule.',
            'image.dimensions' => 'Image entre 64 et 2048 pixels de côté.', 'code.unique' => 'Ce code existe déjà.', 'label.unique' => 'Ce nom existe déjà.']);
    }

    private function storeImage(Request $r, VehicleType $v): void
    {
        if (! $r->hasFile('image')) {
            return;
        }
        $old = $v->image_path;
        $ver = $v->exists ? $v->image_version + 1 : 1;
        $f = $r->file('image');
        $path = 'vehicle-types/'.$v->code.'-'.$ver.'.'.strtolower($f->extension() ?: 'png');
        Storage::disk('local')->put($path, $f->get());
        $v->image_path = $path;
        $v->image_version = $ver;
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }
    }

    public function storeVehicle(Request $r)
    {
        $d = $this->vehicleRules($r, null);
        $v = new VehicleType(collect($d)->except('image')->all() + ['sort' => (int) (VehicleType::max('sort') ?? 0) + 10]);
        $this->storeImage($r, $v);
        $v->save();
        Vehicles::flush();
        Platform::audit($r->user(), 'catalog.vehicle_created', 'vehicle_type', $v->code, after: collect($d)->except('image')->all());

        return response()->json(['data' => $this->vehicleRow($v)], 201);
    }

    public function updateVehicle(Request $r, VehicleType $vehicle)
    {
        $before = $vehicle->only(['label', 'parcel_size', 'required_docs', 'shipper_visible', 'active', 'sort', 'image_version']);
        $d = $this->vehicleRules($r, $vehicle);
        $vehicle->fill(collect($d)->except('image')->all());
        $this->storeImage($r, $vehicle);
        $vehicle->save();
        Vehicles::flush();
        Platform::audit($r->user(), 'catalog.vehicle_updated', 'vehicle_type', $vehicle->code, before: $before, after: $vehicle->only(array_keys($before)));

        return response()->json(['data' => $this->vehicleRow($vehicle)]);
    }

    /** Suppression définitive si jamais utilisé ; sinon désactivation (l'historique garde son libellé). */
    public function destroyVehicle(Request $r, VehicleType $vehicle)
    {
        $used = CourierProfile::where('vehicle', $vehicle->code)->exists() || DeliveryRequest::where('vehicle_type', $vehicle->code)->exists();
        if ($used) {
            $vehicle->update(['active' => false]);
            $out = 'deactivated';
        } else {
            if ($vehicle->image_path) {
                Storage::disk('local')->delete($vehicle->image_path);
            }
            $vehicle->delete();
            foreach (MinPriceRule::all() as $x) {
                $left = array_values(array_diff($x->vehicles ?? [], [$vehicle->code]));
                $left ? $x->update(['vehicles' => $left]) : $x->delete();
            }
            $out = 'deleted';
        }
        Vehicles::flush();
        Platform::audit($r->user(), 'catalog.vehicle_'.$out, 'vehicle_type', $vehicle->code);

        return response()->json(['data' => ['result' => $out]]);
    }

    private function ruleData(Request $r, ?MinPriceRule $rule): array
    {
        $d = $r->validate([
            'from_km' => 'required|integer|min:1|max:10000', 'to_km' => 'nullable|integer|gte:from_km|max:10000',
            'price_xof' => 'required|integer|min:100|max:10000000|multiple_of:100',
            'vehicles' => 'required|array|min:1', 'vehicles.*' => ['distinct', Rule::in(VehicleType::pluck('code')->all())],
        ], ['to_km.gte' => 'Doit être supérieur ou égal au début.', 'vehicles.required' => 'Cochez au moins un type de véhicule.', 'vehicles.min' => 'Cochez au moins un type de véhicule.',
            'price_xof.multiple_of' => 'Montant par pas de 100 F CFA.', 'from_km.min' => 'À partir de 1 km.']);
        $d['vehicles'] = array_values($d['vehicles']);
        $a = (int) $d['from_km'];
        $b = $d['to_km'] === null ? PHP_INT_MAX : (int) $d['to_km'];
        foreach (MinPriceRule::when($rule, fn ($q) => $q->where('id', '!=', $rule->id))->get() as $x) {
            $xb = $x->to_km === null ? PHP_INT_MAX : $x->to_km;
            $common = array_intersect($d['vehicles'], $x->vehicles ?? []);
            if ($common && $a <= $xb && $x->from_km <= $b) {
                throw ValidationHelper::fail('from_km', 'Chevauche la tranche '.$x->from_km.'–'.($x->to_km ?? '∞').' km déjà définie pour : '.implode(', ', array_map(fn ($c) => Vehicles::label($c), $common)).'.');
            }
        }

        return $d;
    }

    public function storeRule(Request $r)
    {
        $x = MinPriceRule::create($this->ruleData($r, null));
        Vehicles::flush();
        Platform::audit($r->user(), 'catalog.min_price_created', 'min_price_rule', $x->id, after: $this->ruleRow($x));

        return response()->json(['data' => $this->ruleRow($x)], 201);
    }

    public function updateRule(Request $r, MinPriceRule $rule)
    {
        $before = $this->ruleRow($rule);
        $rule->update($this->ruleData($r, $rule));
        Vehicles::flush();
        Platform::audit($r->user(), 'catalog.min_price_updated', 'min_price_rule', $rule->id, before: $before, after: $this->ruleRow($rule));

        return response()->json(['data' => $this->ruleRow($rule)]);
    }

    public function destroyRule(Request $r, MinPriceRule $rule)
    {
        $before = $this->ruleRow($rule);
        $rule->delete();
        Vehicles::flush();
        Platform::audit($r->user(), 'catalog.min_price_deleted', 'min_price_rule', $before['id'], before: $before);

        return response()->json(['data' => ['result' => 'deleted']]);
    }
}
