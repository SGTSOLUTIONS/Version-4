<?php

namespace App\Http\Controllers;

use App\Helpers\CommonHelper;
use App\Models\Ward;
use App\Models\Zone;
use App\Models\Corporation;
use App\Services\WardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\MissingBillExport;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Schema;

class WardController extends Controller
{
    protected $wardService;

    public function __construct(WardService $wardService)
    {
        $this->wardService = $wardService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $user = Auth::user();

            if ($user->role == 'commissioner') {
                $corporations = Corporation::where('id', $user->corporation_id)
                    ->where('status', 'active')
                    ->orderBy('name')
                    ->get();

                $zones = Zone::where('corp_id', $user->corporation_id)
                    ->where('status', 'active')
                    ->with('corporation')
                    ->orderBy('zone_name')
                    ->get();
            } else {
                $corporations = Corporation::where('status', 'active')
                    ->orderBy('name')
                    ->get();

                $zones = Zone::with('corporation')
                    ->where('status', 'active')
                    ->orderBy('zone_name')
                    ->get();
            }

            return view('main.admin.ward', compact('corporations', 'zones'));
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to load page: ' . $e->getMessage());
        }
    }

    /**
     * Get list of wards for AJAX datatable.
     */
    public function list(Request $request)
    {
        try {
            $user = Auth::user();

            $query = Ward::with(['zone.corporation', 'zone']);

            if ($user->role == 'commissioner') {
                $query->whereHas('zone', function ($q) use ($user) {
                    $q->where('corp_id', $user->corporation_id);
                });
            }

            if ($request->filled('ward_no')) {
                $query->where('ward_no', 'like', '%' . $request->ward_no . '%');
            }

            if ($request->filled('zone')) {
                $query->where(function ($q) use ($request) {
                    $q->where('zone', 'like', '%' . $request->zone . '%')
                        ->orWhereHas('zone', function ($sub) use ($request) {
                            $sub->where('zone_name', 'like', '%' . $request->zone . '%');
                        });
                });
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('zone_id')) {
                $query->where('zone_id', $request->zone_id);
            }

            if ($user->role != 'commissioner' && $request->filled('corp_id')) {
                $query->whereHas('zone', function ($q) use ($request) {
                    $q->where('corp_id', $request->corp_id);
                });
            }

            $wards = $query->latest()->paginate(12);

            $wards->getCollection()->transform(function ($ward) {
                $ward->road_names = [];

                // IMPORTANT: Check the relationship, not the column
                // Use relationLoaded to check if the relationship is loaded
                // Use getRelation() to get the relationship object
                $zoneRelation = $ward->getRelation('zone');

                if (!$zoneRelation) {
                    $ward->table_error = 'Zone not found';
                    $ward->zone_id_debug = $ward->zone_id;
                    $ward->zone_name_debug = $ward->zone; // The string column
                    return $ward;
                }

                $misTableName = 'mis_' . $zoneRelation->corp_id;
                $ward->mis_table = $misTableName;

                if (Schema::hasTable($misTableName)) {
                    $ward->road_names = DB::table($misTableName)
                        ->where('ward_no', $ward->ward_no)
                        ->whereNotNull('road_name')
                        ->where('road_name', '!=', '')
                        ->distinct()
                        ->orderBy('road_name')
                        ->pluck('road_name')
                        ->toArray();
                } else {
                    $ward->table_error = 'Table not found';
                }

                return $ward;
            });

            return response()->json([
                'status' => true,
                'data' => $wards,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to load wards: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $user = Auth::user();

            // Commissioner permission check
            if ($user->role == 'commissioner') {
                $zone = Zone::find($request->zone_id);
                if (!$zone || $zone->corp_id != $user->corporation_id) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You can only create wards in your corporation\'s zones'
                    ], 403);
                }
            }

            $validator = Validator::make($request->all(), [
                'corp_id' => 'required|exists:corporations,id',
                'zone_id' => 'required|exists:zones,id',
                'ward_no' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('wards', 'ward_no')->whereNull('deleted_at'),
                ],
                'drone_image' => 'nullable|image|mimes:jpeg,png,jpg,gif',
                'extent_left' => 'nullable',
                'extent_right' => 'nullable',
                'extent_top' => 'nullable',
                'extent_bottom' => 'nullable',
                'boundary_file' => 'nullable|file|mimes:json,geojson|max:5120',
                'zone' => 'nullable|string|max:255',
                'status' => 'required|in:active,inactive',
                'contact_person' => 'nullable|string|max:255',
                'designation' => 'nullable|string|max:255',
                'phone' => 'nullable|string|max:20',
                'polygon_file' => 'nullable|file',
                'road_file' => 'nullable|file',
                'email' => 'nullable|email|max:255',
                'address' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Start transaction
            DB::beginTransaction();

            try {
                // Verify zone belongs to selected corporation
                $zone = Zone::where('id', $request->zone_id)
                    ->where('corp_id', $request->corp_id)
                    ->first();

                if (!$zone) {
                    throw new \Exception('Selected zone does not belong to the chosen corporation');
                }

                // Handle drone image upload
                $droneImagePath = null;
                if ($request->hasFile('drone_image')) {
                    $droneImagePath = CommonHelper::uploadProfileImage(
                        $request->file('drone_image'),
                        'wards/drone-images'
                    );
                }

                // Handle GeoJSON boundary file upload
                $boundary = null;
                if ($request->hasFile('boundary_file')) {
                    $geojsonData = json_decode(
                        file_get_contents($request->file('boundary_file')->getRealPath()),
                        true
                    );

                    if (isset($geojsonData['features'][0]['geometry']['coordinates'])) {
                        $boundary = json_encode([
                            'coordinates' => $geojsonData['features'][0]['geometry']['coordinates']
                        ]);
                    } else {
                        throw new \Exception('Invalid GeoJSON format.');
                    }
                }

                // Create ward
                $ward = Ward::create([
                    'zone_id' => $request->zone_id,
                    'ward_no' => $request->ward_no,
                    'drone_image' => $droneImagePath,
                    'extent_left' => $request->extent_left,
                    'extent_right' => $request->extent_right,
                    'extent_top' => $request->extent_top,
                    'extent_bottom' => $request->extent_bottom,
                    'boundary' => $boundary,
                    'zone_name' => $request->zone,
                    'status' => $request->status,
                    'contact_person' => $request->contact_person,
                    'designation' => $request->designation,
                    'phone' => $request->phone,
                    'email' => $request->email,
                    'address' => $request->address,
                ]);

                // Create ward tables
                $createTable = $this->wardService->createWardTables($ward->id);
                if ($createTable) {
                    $polygonTable = $createTable['polygon'];
                    $pointTable = $createTable['point'];
                    $lineTable = $createTable['line'];
                    if ($request->hasFile('polygon_file')) {
                        $result = $this->wardService->createPolygonUpdate(
                            $polygonTable,
                            $pointTable,
                            $request->file('polygon_file')
                        );
                    }
                    if ($request->hasFile('road_file')) {
                        $result = $this->wardService->storeSingleLine(
                            $lineTable,
                            $request->file('road_file')
                        );
                    }
                }

                // Commit transaction
                DB::commit();

                return response()->json([
                    'status' => true,
                    'message' => 'Ward created successfully',
                    'data' => $ward->load(['zone.corporation', 'zone'])
                ], 201);
            } catch (\Throwable $e) {
                try {
                    if (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }
                } catch (\Throwable $rollbackError) {
                }

                return response()->json([
                    'status' => false,
                    'message' => $e->getMessage(),
                ], 500);
            }
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Ward $ward)
    {
        try {
            $user = Auth::user();

            if ($user->role == 'commissioner') {
                $zone = Zone::find($ward->zone_id);
                if (!$zone || $zone->corp_id != $user->corporation_id) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized to view this ward'
                    ], 403);
                }
            }

            $ward->load(['zone.corporation', 'zone']);

            return response()->json([
                'status' => true,
                'data' => $ward
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to load ward: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */

    public function update(Request $request, Ward $ward)
    {
        $oldDroneImage = null;
        $newDroneImage = null;
        $committed = false;

        try {

            $user = Auth::user();

            // ==========================================
            // 1. COMMISSIONER AUTHORIZATION
            // ==========================================

            if ($user->role == 'commissioner') {

                $zone = Zone::find($ward->zone_id);

                if (!$zone || $zone->corp_id != $user->corporation_id) {

                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized to update this ward'
                    ], 403);
                }

                $newZone = Zone::find($request->zone_id);

                if (
                    !$newZone ||
                    $newZone->corp_id != $user->corporation_id
                ) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You can only update wards in your corporation zones'
                    ], 403);
                }
            }

            // ==========================================
            // 2. VALIDATION
            // ==========================================

            $validator = Validator::make($request->all(), [

                'corp_id' => 'required|exists:corporations,id',

                'zone_id' => 'required|exists:zones,id',

                'ward_no' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('wards', 'ward_no')
                        ->ignore($ward->id)
                        ->whereNull('deleted_at'),
                ],

                'drone_image' => 'nullable|image|mimes:jpeg,jpg,png,gif,webp',

                'extent_left' => 'nullable',
                'extent_right' => 'nullable',
                'extent_top' => 'nullable',
                'extent_bottom' => 'nullable',

                'boundary_file' => 'nullable|file|mimes:json,geojson|max:5120',

                'polygon_file' => 'nullable|file',

                'road_file' => 'nullable|file',

                'zone' => 'nullable|string|max:255',

                'status' => 'required|in:active,inactive',

                'contact_person' => 'nullable|string|max:255',

                'designation' => 'nullable|string|max:255',

                'phone' => 'nullable|string|max:20',

                'email' => 'nullable|email|max:255',

                'address' => 'nullable|string',

            ]);

            if ($validator->fails()) {

                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            // ==========================================
            // 3. VERIFY CORPORATION AND ZONE
            // ==========================================

            $zone = Zone::where('id', $request->zone_id)
                ->where('corp_id', $request->corp_id)
                ->first();

            if (!$zone) {

                return response()->json([
                    'status' => false,
                    'message' => 'Selected zone does not belong to the chosen corporation'
                ], 422);
            }

            // ==========================================
            // 4. ENSURE WARD TABLES EXIST
            // ==========================================

            $createTable = $this->wardService
                ->createWardTables($ward->id);

            // ==========================================
            // 5. START DATABASE TRANSACTION
            // ==========================================

            DB::beginTransaction();

            // Lock ward to prevent simultaneous updates

            $ward = Ward::whereKey($ward->id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldDroneImage = $ward->drone_image;

            // ==========================================
            // 6. UPLOAD NEW DRONE IMAGE
            // ==========================================

            if ($request->hasFile('drone_image')) {

                $newDroneImage = CommonHelper::uploadProfileImage(
                    $request->file('drone_image'),
                    'wards/drone-images'
                );

                $ward->drone_image = $newDroneImage;
            }

            // If no new image is uploaded,
            // existing drone image remains unchanged.

            // ==========================================
            // 7. GEOJSON BOUNDARY FILE
            // ==========================================

            if ($request->hasFile('boundary_file')) {

                $geojsonData = json_decode(
                    file_get_contents(
                        $request->file('boundary_file')->getRealPath()
                    ),
                    true
                );

                if (
                    !isset(
                        $geojsonData['features'][0]['geometry']['coordinates']
                    )
                ) {
                    throw new \Exception(
                        'Invalid GeoJSON boundary format.'
                    );
                }

                $ward->boundary = json_encode([
                    'coordinates' =>
                    $geojsonData['features'][0]['geometry']['coordinates']
                ]);
            }

            // ==========================================
            // 8. UPDATE WARD INFORMATION
            // ==========================================

            $ward->zone_id = $request->zone_id;

            $ward->ward_no = $request->ward_no;

            $ward->extent_left = $request->extent_left;

            $ward->extent_right = $request->extent_right;

            $ward->extent_top = $request->extent_top;

            $ward->extent_bottom = $request->extent_bottom;

            $ward->zone_name = $request->input(
                'zone_name',
                $request->input('zone')
            );

            $ward->status = $request->status;

            $ward->contact_person = $request->contact_person;

            $ward->designation = $request->designation;

            $ward->phone = $request->phone;

            $ward->email = $request->email;

            $ward->address = $request->address;

            $ward->save();

            // ==========================================
            // 9. POLYGON AND ROAD FILE UPLOAD
            // ==========================================

            if ($createTable) {

                $polygonTable = $createTable['polygon'];

                $pointTable = $createTable['point'];

                $lineTable = $createTable['line'];

                // Polygon file upload

                if ($request->hasFile('polygon_file')) {

                    $this->wardService->createPolygonUpdate(
                        $polygonTable,
                        $pointTable,
                        $request->file('polygon_file')
                    );
                }

                // Road file upload

                if ($request->hasFile('road_file')) {

                    $this->wardService->storeSingleLine(
                        $lineTable,
                        $request->file('road_file')
                    );
                }
            }

            // ==========================================
            // 10. COMMIT DATABASE TRANSACTION
            // ==========================================

            DB::commit();

            $committed = true;

            // ==========================================
            // 11. DELETE OLD DRONE IMAGE
            // ==========================================

            if (
                !empty($newDroneImage) &&
                !empty($oldDroneImage) &&
                $oldDroneImage !== $newDroneImage
            ) {
                try {

                    CommonHelper::deleteProfileImage(
                        $oldDroneImage
                    );
                } catch (\Throwable $deleteError) {

                    report($deleteError);
                }
            }

            // ==========================================
            // 12. SUCCESS RESPONSE
            // ==========================================

            return response()->json([

                'status' => true,

                'message' => 'Ward updated successfully',

                'data' => $ward->load([
                    'zone.corporation',
                    'zone'
                ]),

            ]);
        } catch (\Throwable $e) {

            // ==========================================
            // 13. ROLLBACK DATABASE
            // ==========================================

            if (!$committed) {

                if (DB::transactionLevel() > 0) {

                    DB::rollBack();
                }

                // Delete newly uploaded image if update failed.
                // Existing old image remains unchanged.

                if (!empty($newDroneImage)) {

                    try {

                        CommonHelper::deleteProfileImage(
                            $newDroneImage
                        );
                    } catch (\Throwable $deleteError) {

                        report($deleteError);
                    }
                }
            }

            report($e);

            return response()->json([

                'status' => false,

                'message' => $committed
                    ? 'Ward saved, but failed to load response.'
                    : 'Failed to update ward.',

            ], 500);
        }
    }


    public function destroy(Ward $ward)
    {
        try {

            $user = Auth::user();

            // ==========================================
            // 1. AUTHORIZATION
            // ==========================================

            if ($user->role == 'commissioner') {

                return response()->json([
                    'status' => false,
                    'message' => 'Commissioners cannot delete wards'
                ], 403);
            }

            // ==========================================
            // 2. GET EXISTING IMAGE PATH
            // ==========================================

            $oldDroneImage = $ward->drone_image;

            // ==========================================
            // 3. DROP WARD TABLES
            // ==========================================

            $this->wardService->dropWardTables($ward->id);

            // ==========================================
            // 4. DELETE WARD
            // ==========================================

            DB::transaction(function () use ($ward) {

                $ward->delete();
            });

            // ==========================================
            // 5. DELETE DRONE IMAGE
            // ==========================================

            if (!empty($oldDroneImage)) {

                try {

                    CommonHelper::deleteProfileImage(
                        $oldDroneImage
                    );
                } catch (\Throwable $deleteError) {

                    report($deleteError);
                }
            }

            // ==========================================
            // 6. SUCCESS RESPONSE
            // ==========================================

            return response()->json([

                'status' => true,

                'message' => 'Ward deleted successfully'

            ]);
        } catch (\Throwable $e) {

            report($e);

            return response()->json([

                'status' => false,

                'message' => 'Failed to delete ward.'

            ], 500);
        }
    }

    /**
     * Get wards by zone for dropdown.
     */
    public function getWardsByZone($zoneId)
    {
        try {
            $wards = Ward::where('zone_id', $zoneId)
                ->where('status', 'active')
                ->orderBy('ward_no')
                ->get(['id', 'ward_no']);

            return response()->json([
                'status' => true,
                'data' => $wards
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to fetch wards'
            ], 500);
        }
    }

    /**
     * Update ward status (activate/deactivate).
     */
    public function updateStatus(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'status' => 'required|in:active,inactive'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $ward = Ward::findOrFail($id);
            $ward->status = $request->status;
            $ward->save();

            return response()->json([
                'status' => true,
                'message' => 'Ward status updated successfully',
                'data' => $ward
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to update status: ' . $e->getMessage()
            ], 500);
        }
    }

    public function missingBuiilding($ward_id)
    {
        try {

            $polygonDataTable = "polygon_data_" . $ward_id;
            $polygonTable     = "polygons_" . $ward_id;

            $missingBuildings = DB::table($polygonTable)
                ->whereNotIn('gisid', function ($query) use ($polygonDataTable) {
                    $query->select('gisid')
                        ->from($polygonDataTable);
                })
                ->get();

            $features = [];

            foreach ($missingBuildings as $building) {

                $coordinates = json_decode($building->coordinates, true);

                if (!$coordinates) {
                    continue;
                }

                // Convert to valid GeoJSON Polygon
                if ($building->type == 'Polygon') {

                    // If coordinates are stored as [[x,y],[x,y],...]
                    if (isset($coordinates[0][0]) && is_numeric($coordinates[0][0])) {
                        $coordinates = [$coordinates];
                    }

                    // Close polygon if not closed
                    $ring = &$coordinates[0];

                    if ($ring[0] != end($ring)) {
                        $ring[] = $ring[0];
                    }
                }

                $features[] = [
                    "type" => "Feature",
                    "properties" => [
                        "gisid"  => $building->gisid,
                        "sqfeet" => $building->sqfeet,
                    ],
                    "geometry" => [
                        "type" => $building->type,
                        "coordinates" => $coordinates
                    ]
                ];
            }

            $geojson = [
                "type" => "FeatureCollection",
                "features" => $features
            ];

            return response()->streamDownload(function () use ($geojson) {
                echo json_encode($geojson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }, "missing_buildings_{$ward_id}.geojson", [
                'Content-Type' => 'application/geo+json',
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }

    public function exportAllPolygons($ward_id)
    {

        try {
            $polygonTable = "polygons_" . $ward_id;

            // Check if table exists
            if (!Schema::hasTable($polygonTable)) {
                return response()->json([
                    "success" => false,
                    "message" => "Polygon table not found for ward #{$ward_id}"
                ], 404);
            }

            $allBuildings = DB::table($polygonTable)->get();

            if ($allBuildings->isEmpty()) {
                return response()->json([
                    "success" => false,
                    "message" => "No polygons found for ward #{$ward_id}"
                ], 404);
            }

            $features = [];

            foreach ($allBuildings as $building) {

                // IMPORTANT:
                // Read coordinates exactly as stored.
                // DO NOT transform/reproject them.
                $coordinates = json_decode($building->coordinates, true);

                if (!$coordinates) {
                    continue;
                }

                // Convert to valid GeoJSON Polygon structure
                // WITHOUT changing coordinate values.
                if (($building->type ?? 'Polygon') === 'Polygon') {

                    // Stored as:
                    // [[x,y],[x,y],[x,y]]
                    //
                    // GeoJSON requires:
                    // [[[x,y],[x,y],[x,y]]]
                    if (
                        isset($coordinates[0][0]) &&
                        is_numeric($coordinates[0][0])
                    ) {
                        $coordinates = [$coordinates];
                    }

                    // Close polygon ring if necessary.
                    if (isset($coordinates[0]) && is_array($coordinates[0])) {

                        $ring = &$coordinates[0];

                        if (!empty($ring)) {
                            $first = $ring[0];
                            $last  = $ring[count($ring) - 1];

                            if ($first !== $last) {
                                $ring[] = $first;
                            }
                        }
                    }
                }

                $features[] = [
                    "type" => "Feature",

                    "properties" => [
                        "gisid"  => $building->gisid,
                        "sqfeet" => $building->sqfeet,
                        "type"   => $building->type ?? 'Polygon',
                    ],

                    "geometry" => [
                        "type" => $building->type ?? 'Polygon',

                        // EXACT SAME COORDINATES.
                        // No projection conversion.
                        "coordinates" => $coordinates
                    ]
                ];
            }

            $geojson = [
                "type" => "FeatureCollection",

                // IMPORTANT:
                // Replace 32644 with YOUR actual stored EPSG code.
                // This does NOT transform the coordinates.
                "crs" => [
                    "type" => "name",
                    "properties" => [
                        "name" => "urn:ogc:def:crs:EPSG::32644"
                    ]
                ],

                "features" => $features
            ];

            $fileName = "all_polygons_ward_{$ward_id}.geojson";

            return response()->streamDownload(
                function () use ($geojson) {

                    echo json_encode(
                        $geojson,
                        JSON_PRETTY_PRINT |
                            JSON_UNESCAPED_SLASHES |
                            JSON_UNESCAPED_UNICODE |
                            JSON_PRESERVE_ZERO_FRACTION
                    );
                },
                $fileName,
                [
                    'Content-Type' => 'application/geo+json',
                    'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
                ]
            );
        } catch (\Throwable $e) {

            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }


    public function exportAllRoads($ward_id)
    {
        try {
            $lineTable = "lines_" . $ward_id;

            // Check if table exists
            if (!Schema::hasTable($lineTable)) {
                return response()->json([
                    "success" => false,
                    "message" => "Line table not found for ward #{$ward_id}"
                ], 404);
            }

            $allLines = DB::table($lineTable)->get();

            if ($allLines->isEmpty()) {
                return response()->json([
                    "success" => false,
                    "message" => "No lines found for ward #{$ward_id}"
                ], 404);
            }

            $features = [];

            foreach ($allLines as $line) {
                $coordinates = json_decode($line->coordinates, true);

                if (!$coordinates) {
                    continue;
                }

                // Convert to valid GeoJSON LineString format if needed
                if ($line->type == 'LineString') {
                    // If coordinates are stored as [[x,y],[x,y],...] (already correct format)
                    // No conversion needed for LineString, but we ensure it's a valid array
                    if (!isset($coordinates[0][0]) || !is_numeric($coordinates[0][0])) {
                        // If stored in a different format, attempt to fix
                        if (isset($coordinates[0]) && is_array($coordinates[0]) && isset($coordinates[0][0]) && is_numeric($coordinates[0][0])) {
                            // Already correct
                        } else {
                            // Try to convert if it's a flat array
                            continue;
                        }
                    }
                }

                $features[] = [
                    "type" => "Feature",
                    "properties" => [
                        "gisid" => $line->gisid,
                        "type" => $line->type ?? 'LineString',
                        "road_name" => $line->road_name ?? null,
                        "pincode" => $line->pincode ?? null,
                    ],
                    "geometry" => [
                        "type" => $line->type ?? 'LineString',
                        "coordinates" => $coordinates
                    ]
                ];
            }

            $geojson = [
                "type" => "FeatureCollection",
                "features" => $features
            ];

            $fileName = "all_lines_ward_{$ward_id}.geojson";

            return response()->streamDownload(function () use ($geojson) {
                echo json_encode($geojson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }, $fileName, [
                'Content-Type' => 'application/geo+json',
                'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }
    public function missingBuiildingExcel($ward_id)
    {
        try {

            $polygonDataTable = "polygon_data_" . $ward_id;
            $polygonTable     = "polygons_" . $ward_id;

            $missingBuildings = DB::table($polygonTable)
                ->whereNotIn('gisid', function ($query) use ($polygonDataTable) {
                    $query->select('gisid')
                        ->from($polygonDataTable);
                })
                ->get();

            $fileName = "missing_buildings_{$ward_id}.csv";

            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename={$fileName}",
            ];

            $callback = function () use ($missingBuildings) {

                $file = fopen('php://output', 'w');

                // Header Row
                fputcsv($file, [
                    'GISID',
                    'Type',
                    'SqFeet',
                ]);

                foreach ($missingBuildings as $building) {

                    fputcsv($file, [
                        $building->gisid,
                        $building->type,
                        $building->sqfeet,
                    ]);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        } catch (\Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile()
            ], 500);
        }
    }
    public function missingBillExcel(Request $request, $ward_id)
    {
        try {

            $roadName = $request->query('road_name');


            $ward = Ward::findOrFail($ward_id);
            $zone = Zone::findOrFail($ward->zone_id);


            $misTable = 'mis_' . $zone->corp_id;
            $pointDataTable = 'point_data_' . $ward_id;


            $query = DB::table($misTable)
                ->where('ward_no', $ward->ward_no);

            // Road filter
            if ($roadName && strtolower($roadName) != 'all') {
                $query->where('road_name', $roadName);
            }


            $missingbill = $query
                ->whereNotIn('assessment', function ($subQuery) use ($pointDataTable) {

                    $subQuery->select('assessment')
                        ->from($pointDataTable);
                })
                ->get();


            if ($missingbill->isEmpty()) {

                return response()->json([
                    'success' => false,
                    'message' => 'No missing records found'
                ], 404);
            }


            // File name
            $fileName = (!empty($roadName) && strtolower($roadName) !== 'all')
                ? "{$roadName}_missing_{$ward_id}.xlsx"
                : "missing_bill_{$ward_id}.xlsx";

            return Excel::download(
                new MissingBillExport($missingbill),
                $fileName
            );
        } catch (\Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line' => $e->getLine()
            ], 500);
        }
    }
    public function misBillExcel(Request $request, $ward_id)
    {
        try {
            $roadName = $request->query('road_name');

            $ward = Ward::findOrFail($ward_id);
            $zone = Zone::findOrFail($ward->zone_id);

            $misTable = 'mis_' . $zone->corp_id;

            $query = DB::table($misTable)
                ->where('ward_no', $ward->ward_no);

            // Filter by road name
            if (!empty($roadName) && strtolower($roadName) !== 'all') {
                $query->where('road_name', $roadName);
            }
            $data = $query->get();

            // File name
            $fileName = (!empty($roadName) && strtolower($roadName) !== 'all')
                ? "{$roadName}_{$ward_id}.xlsx"
                : "mis_bill_{$ward_id}.xlsx";

            return Excel::download(
                new MissingBillExport($data),
                $fileName
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
            ], 500);
        }
    }
    public function ugdTaxExcel(Request $request, $ward_id)
    {
        try {
            $roadName = $request->query('road_name');

            $ward = Ward::findOrFail($ward_id);
            $zone = Zone::findOrFail($ward->zone_id);

            $ugdTable = 'ugd_tax_' . $zone->corp_id;

            $query = DB::table($ugdTable)
                ->where('ward_no', $ward->ward_no);

            if (!empty($roadName) && strtolower($roadName) !== 'all') {
                $query->where('road_name', $roadName);
            }
            $data = $query->get();
            $fileName = (!empty($roadName) && strtolower($roadName) !== 'all')
                ? "{$roadName}_{$ward_id}.xlsx"
                : "ugd_tax_{$ward_id}.xlsx";

            return Excel::download(
                new MissingBillExport($data),
                $fileName
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
            ], 500);
        }
    }
    public function professionalTaxExcel(Request $request, $ward_id)
    {
        try {
            $roadName = $request->query('road_name');

            $ward = Ward::findOrFail($ward_id);
            $zone = Zone::findOrFail($ward->zone_id);

            $professionalTable = 'professional_tax_' . $zone->corp_id;

            $query = DB::table($professionalTable)
                ->where('ward_no', $ward->ward_no);

            if (!empty($roadName) && strtolower($roadName) !== 'all') {
                $query->where('road_name', $roadName);
            }
            $data = $query->get();
            $fileName = (!empty($roadName) && strtolower($roadName) !== 'all')
                ? "{$roadName}_{$ward_id}.xlsx"
                : "professional_tax_{$ward_id}.xlsx";

            return Excel::download(
                new MissingBillExport($data),
                $fileName
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
            ], 500);
        }
    }
    public function waterTaxExcel(Request $request, $ward_id)
    {
        try {
            $roadName = $request->query('road_name');

            $ward = Ward::findOrFail($ward_id);
            $zone = Zone::findOrFail($ward->zone_id);

            $waterTable = 'water_tax_' . $zone->corp_id;

            $query = DB::table($waterTable)
                ->where('ward_no', $ward->ward_no);

            if (!empty($roadName) && strtolower($roadName) !== 'all') {
                $query->where('road_name', $roadName);
            }
            $data = $query->get();

            $fileName = (!empty($roadName) && strtolower($roadName) !== 'all')
                ? "{$roadName}_{$ward_id}.xlsx"
                : "water_tax_{$ward_id}.xlsx";

            return Excel::download(
                new MissingBillExport($data),
                $fileName
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
            ], 500);
        }
    }
    public function missingBillPdf(Request $request, $ward_id)
    {
        try {

            $roadName = $request->query('road_name');


            $ward = Ward::findOrFail($ward_id);
            $zone = Zone::findOrFail($ward->zone_id);


            $misTable = 'mis_' . $zone->corp_id;
            $pointDataTable = 'point_data_' . $ward_id;

            $query = DB::table($misTable)
                ->where('ward_no', $ward->ward_no);


            // Road filter
            if ($roadName && strtolower($roadName) != 'all') {
                $query->where('road_name', $roadName);
            }


            $missingbill = $query
                ->whereNotIn('assessment', function ($subQuery) use ($pointDataTable) {

                    $subQuery->select('assessment')
                        ->from($pointDataTable);
                })
                ->get();


            if ($missingbill->isEmpty()) {

                return response()->json([
                    'success' => false,
                    'message' => 'No missing records found.',
                ], 404);
            }


            $pdf = Pdf::loadView('exports.missing_bill_pdf', [
                'missingbill' => $missingbill,
                'ward'        => $ward,
                'roadName'    => $roadName,
            ])
                ->setPaper('a4', 'landscape');


            $fileName = "missing_bill_{$ward_id}_" .
                str_replace(['.', ' '], '_', $roadName ?? 'all') .
                ".pdf";


            return $pdf->download($fileName);
        } catch (\Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
            ], 500);
        }
    }

    public function exportPointDataPdf($ward_id)
    {
        try {
            $pointTable   = "point_data_" . $ward_id;
            $polygonTable = "polygon_data_" . $ward_id;

            if (!Schema::hasTable($pointTable)) {
                return response()->json([
                    "success" => false,
                    "message" => "Point data table not found for ward #{$ward_id}"
                ], 404);
            }

            $rows = DB::table($pointTable)->get();

            if ($rows->isEmpty()) {
                return response()->json([
                    "success" => false,
                    "message" => "No point data found for ward #{$ward_id}"
                ], 404);
            }

            $columns = Schema::getColumnListing($pointTable);

            // ------------------------------------------------------------
            // Fetch polygon asset image (image1)
            // ------------------------------------------------------------
            $polygonImageBase64 = null;
            $polygonImagePath   = null;

            if (Schema::hasTable($polygonTable)) {
                $polygon = DB::table($polygonTable)->first();

                if ($polygon && !empty($polygon->image1)) {
                    $polygonImagePath = $polygon->image1;

                    $absolute = $this->resolveAssetPath($polygonImagePath);

                    if ($absolute && file_exists($absolute)) {
                        $mime = mime_content_type($absolute) ?: 'image/png';
                        $polygonImageBase64 = 'data:' . $mime . ';base64,'
                            . base64_encode(file_get_contents($absolute));
                    }
                }
            }

            // ------------------------------------------------------------
            // Prepare rows (keep all columns, truncate huge strings)
            // ------------------------------------------------------------
            $preparedRows = [];
            foreach ($rows as $row) {
                $rowArray = (array) $row;
                $clean = [];
                foreach ($columns as $col) {
                    $value = $rowArray[$col] ?? null;
                    if (is_string($value) && strlen($value) > 5000) {
                        $value = substr($value, 0, 5000) . '...[truncated]';
                    }
                    $clean[$col] = $value;
                }
                $preparedRows[] = $clean;
            }

            $pdf = Pdf::loadView('exports.point_data_pdf', [
                'ward_id'            => $ward_id,
                'columns'            => $columns,
                'rows'               => $preparedRows,
                'polygonImageBase64' => $polygonImageBase64,
                'polygonImagePath'   => $polygonImagePath,
            ])->setPaper('a4', 'landscape');

            $fileName = "point_data_ward_{$ward_id}.pdf";

            return $pdf->download($fileName);
        } catch (\Throwable $e) {
            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }


    private function resolveAssetPath(string $path): ?string
    {
        $clean = ltrim($path, '/');

        $candidates = [
            $path,
            public_path($clean),
            base_path($clean),
            base_path('public/' . $clean),
            storage_path('app/public/' . $clean),
            storage_path('app/' . $clean),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }


    public function exportPointDataExcel($ward_id)
    {
        try {
            $table = "point_data_" . $ward_id;

            if (!Schema::hasTable($table)) {
                return response()->json([
                    "success" => false,
                    "message" => "Point data table not found for ward #{$ward_id}"
                ], 404);
            }

            $rows = DB::table($table)->get();

            if ($rows->isEmpty()) {
                return response()->json([
                    "success" => false,
                    "message" => "No point data found for ward #{$ward_id}"
                ], 404);
            }

            $columns = Schema::getColumnListing($table);

            $fileName = "point_data_ward_{$ward_id}.csv";

            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename={$fileName}",
            ];

            $callback = function () use ($rows, $columns) {
                $file = fopen('php://output', 'w');

                // Header row — ALL columns
                fputcsv($file, $columns);

                // Data rows — ALL columns
                foreach ($rows as $row) {
                    $rowArray = (array) $row;
                    $line = [];
                    foreach ($columns as $col) {
                        $value = $rowArray[$col] ?? '';
                        // Flatten arrays/objects to JSON strings for CSV safety
                        if (is_array($value) || is_object($value)) {
                            $value = json_encode($value);
                        }
                        $line[] = $value;
                    }
                    fputcsv($file, $line);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        } catch (\Throwable $e) {
            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }


    public function exportBuildingData($ward_id)
    {
        try {
            $table = "polygons_" . $ward_id;

            if (!Schema::hasTable($table)) {
                return response()->json([
                    "success" => false,
                    "message" => "Polygon table not found for ward #{$ward_id}"
                ], 404);
            }

            $rows = DB::table($table)->get();

            if ($rows->isEmpty()) {
                return response()->json([
                    "success" => false,
                    "message" => "No polygon data found for ward #{$ward_id}"
                ], 404);
            }

            $columns = Schema::getColumnListing($table);

            $features = [];

            foreach ($rows as $row) {
                $rowArray = (array) $row;

                $coordinates = json_decode($row->coordinates ?? '[]', true);

                if (!$coordinates) {
                    continue;
                }

                $type = $row->type ?? 'Polygon';

                // Handle Polygon — wrap and close ring if needed
                if ($type === 'Polygon') {
                    if (isset($coordinates[0][0]) && is_numeric($coordinates[0][0])) {
                        $coordinates = [$coordinates];
                    }
                    if (isset($coordinates[0]) && is_array($coordinates[0])) {
                        $ring = &$coordinates[0];
                        if (!empty($ring) && $ring[0] != end($ring)) {
                            $ring[] = $ring[0];
                        }
                    }
                }

                // Build properties containing EVERY column
                $properties = [];
                foreach ($columns as $col) {
                    if ($col === 'coordinates') {
                        continue; // skip geometry column in properties
                    }
                    $value = $rowArray[$col] ?? null;
                    if (is_string($value) && strlen($value) > 5000) {
                        $value = substr($value, 0, 5000) . '...[truncated]';
                    }
                    $properties[$col] = $value;
                }

                $features[] = [
                    "type" => "Feature",
                    "properties" => $properties,
                    "geometry" => [
                        "type" => $type,
                        "coordinates" => $coordinates
                    ]
                ];
            }

            $geojson = [
                "type" => "FeatureCollection",
                "features" => $features
            ];

            $fileName = "building_data_ward_{$ward_id}.geojson";

            return response()->streamDownload(function () use ($geojson) {
                echo json_encode($geojson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }, $fileName, [
                'Content-Type' => 'application/geo+json',
                'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }


    public function exportBuildingDataExcel($ward_id)
    {
        try {
            $table = "polygons_" . $ward_id;

            if (!Schema::hasTable($table)) {
                return response()->json([
                    "success" => false,
                    "message" => "Polygon table not found for ward #{$ward_id}"
                ], 404);
            }

            $rows = DB::table($table)->get();

            if ($rows->isEmpty()) {
                return response()->json([
                    "success" => false,
                    "message" => "No polygon data found for ward #{$ward_id}"
                ], 404);
            }

            $columns = Schema::getColumnListing($table);

            $fileName = "building_data_ward_{$ward_id}.csv";

            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename={$fileName}",
            ];

            $callback = function () use ($rows, $columns) {
                $file = fopen('php://output', 'w');

                // Header row — ALL columns
                fputcsv($file, $columns);

                // Data rows — ALL columns
                foreach ($rows as $row) {
                    $rowArray = (array) $row;
                    $line = [];
                    foreach ($columns as $col) {
                        $value = $rowArray[$col] ?? '';
                        if (is_array($value) || is_object($value)) {
                            $value = json_encode($value);
                        }
                        $line[] = $value;
                    }
                    fputcsv($file, $line);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        } catch (\Throwable $e) {
            return response()->json([
                "success" => false,
                "message" => $e->getMessage(),
                "line"    => $e->getLine(),
                "file"    => $e->getFile(),
            ], 500);
        }
    }

    /**
     * Helper: return first non-null value from a row for any of the given keys.
     */
    protected function firstExisting(array $row, array $keys)
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null) {
                return $row[$key];
            }
        }
        return null;
    }
}
