<?php

namespace App\Http\Controllers;

use App\Category;
use App\BusinessLocation;
use App\Utils\ModuleUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Yajra\DataTables\Facades\DataTables;

class TaxonomyController extends Controller
{
    /**
     * All Utils instance.
     */
    protected $moduleUtil;

    /**
     * Constructor
     *
     * @param  ProductUtils  $product
     * @return void
     */
    public function __construct(ModuleUtil $moduleUtil)
    {
        $this->moduleUtil = $moduleUtil;
    }

    /**
     * Query ?type= / ?category_type= for taxonomy pages. Empty or bad values would otherwise
     * become where('category_type', null) and match almost no rows (or a single bad row).
     */
    protected function requestedTaxonomyType(string $fallback = 'product'): string
    {
        $type = request()->input('type') ?? request()->input('category_type');
        if ($type === null) {
            return $fallback;
        }
        $type = trim((string) $type);
        if ($type === '' || strcasecmp($type, 'undefined') === 0 || strcasecmp($type, 'null') === 0) {
            return $fallback;
        }

        return $type;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $category_type = $this->requestedTaxonomyType();
        if (in_array($category_type, ['hrm_department', 'hrm_designation'], true) && !request()->ajax()) {
            return $this->hrmTaxonomyPage($category_type);
        }
        if ($category_type == 'product' && ! auth()->user()->can('category.view') && ! auth()->user()->can('category.create')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $can_edit = true;
            if ($category_type == 'product' && ! auth()->user()->can('category.update')) {
                $can_edit = false;
            }

            $can_delete = true;
            if ($category_type == 'product' && ! auth()->user()->can('category.delete')) {
                $can_delete = false;
            }

            $business_id = request()->session()->get('user.business_id');

            $category = Category::where('categories.business_id', $business_id)
                            ->where('category_type', $category_type)
                            ->select(['categories.name', 'short_code', 'categories.description', 'categories.id', 'parent_id', 'categories.business_location']);

            return Datatables::of($category)
                ->addColumn(
                    'action', function ($row) use ($can_edit, $can_delete, $category_type) {
                        $html = '';
                        if ($can_edit) {
                            $html .= '<button data-href="'.action([\App\Http\Controllers\TaxonomyController::class, 'edit'], [$row->id]).'?type='.$category_type.'" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary edit_category_button"><i class="glyphicon glyphicon-edit"></i>'.__('messages.edit').'</button>';
                        }

                        if ($can_delete) {
                            $html .= '&nbsp;<button data-href="'.action([\App\Http\Controllers\TaxonomyController::class, 'destroy'], [$row->id]).'" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_category_button"><i class="glyphicon glyphicon-trash"></i> '.__('messages.delete').'</button>';
                        }

                        return $html;
                    }
                )
                ->addColumn('location_name', function ($row) use ($business_id) {
                    $rawAttr = is_array($row)
                        ? ($row['business_location'] ?? null)
                        : ($row->business_location ?? null);

                    $location_ids = Category::normalizeBusinessLocationIds($rawAttr);
                    if (empty($location_ids) && is_object($row) && method_exists($row, 'getRawOriginal')) {
                        $location_ids = Category::normalizeBusinessLocationIds($row->getRawOriginal('business_location'));
                    }
                    if (empty($location_ids)) {
                        $location_ids = Category::singleBusinessLocationIdsOrEmpty($business_id);
                    }

                    return Category::formatLocationNamesForBusiness($business_id, $location_ids);
                })
                ->editColumn('name', function ($row) {
                    if ($row->parent_id != 0) {
                        return '--'.$row->name;
                    } else {
                        return $row->name;
                    }
                })
                ->removeColumn('id')
                ->removeColumn('parent_id')
                ->addColumn('offline_meta', fn ($row) => $category_type === 'product' ? base64_encode(json_encode(
                    \App\Services\OfflineCategories::record(Category::findOrFail($row->id)), JSON_THROW_ON_ERROR)) : null)
                ->rawColumns(['action'])
                ->make(true);
        }

        $module_category_data = $this->moduleUtil->getTaxonomyData($category_type);
        $offline_markup = null;
        if ($category_type === 'product') {
            $business_id = request()->session()->get('user.business_id');
            $parents = Category::where('business_id', $business_id)->where('category_type', 'product')->where('parent_id', 0)->get();
            $permitted = auth()->user()->permitted_locations();
            $business_locations = BusinessLocation::where('business_id', $business_id)->Active()->when($permitted !== 'all', fn ($q) => $q->whereIn('id', $permitted))
                ->orderBy('name')->get(['id', 'name', 'location_id'])->mapWithKeys(fn ($row) => [$row->id => $row->name.(!empty($row->location_id) ? ' ('.$row->location_id.')' : '')]);
            // The original modal structures are embedded as non-visible data; no additional read requests are scheduled.
            $parent_categories = [0 => ''];
            $category = new Category(['name' => '', 'short_code' => '', 'description' => '', 'parent_id' => 0, 'business_location' => [], 'icon' => 'OFFLINE_ICON']); $category->id = 0;
            $offline_markup = ['create' => view('taxonomy.create', compact('parent_categories', 'module_category_data', 'category_type', 'business_locations'))->render(),
                'edit' => view('taxonomy.edit', compact('category', 'parent_categories', 'module_category_data', 'business_locations') + ['is_parent' => true, 'selected_parent' => null])->render(),
                'actions' => view('taxonomy.partials.offline_actions', ['id' => 'OFFLINE_ID'])->render(),
                'parents' => $parents->map(fn ($row) => \App\Services\OfflineCategories::record($row))->values()->all(),
                'locations' => $business_locations, 'single_location' => Category::singleBusinessLocationIdsOrEmpty($business_id),
                'permissions' => ['create' => auth()->user()->can('category.create'), 'update' => auth()->user()->can('category.update'), 'delete' => auth()->user()->can('category.delete')]];
            foreach (['create', 'edit'] as $key) $offline_markup[$key] = preg_replace('/(<input\b[^>]*name="_token"[^>]*value=")[^"]*(")/i', '$1$2', $offline_markup[$key]);
        }
        return view('taxonomy.index')->with(compact('module_category_data', 'offline_markup'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $category_type = $this->requestedTaxonomyType();
        if (in_array($category_type, ['hrm_department', 'hrm_designation'], true)) {
            return $this->hrmTaxonomyPage($category_type);
        }
        if ($category_type == 'product' && ! auth()->user()->can('category.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = request()->session()->get('user.business_id');

        $module_category_data = $this->moduleUtil->getTaxonomyData($category_type);

        $categories = Category::where('business_id', $business_id)
                        ->where('parent_id', 0)
                        ->where('category_type', $category_type)
                        ->select(['name', 'short_code', 'id'])
                        ->get();

        $parent_categories = [];
        if (! empty($categories)) {
            foreach ($categories as $category) {
                $parent_categories[$category->id] = $category->name;
            }
        }

        $business_locations = BusinessLocation::forDropdown($business_id);

        return view('taxonomy.create')
                    ->with(compact('parent_categories', 'module_category_data', 'category_type', 'business_locations'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $category_type = request()->input('category_type');
        if ($category_type == 'product' && ! auth()->user()->can('category.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $input = $request->only(['name', 'short_code', 'category_type', 'description']);

            if ($category_type == 'product') {
                $singleLoc = Category::singleBusinessLocationIdsOrEmpty($business_id);
                if (count($singleLoc) === 1) {
                    $norm = Category::normalizeBusinessLocationIds((array) ($request->input('business_location') ?? []));
                    if (empty($norm)) {
                        $request->merge(['business_location' => $singleLoc]);
                    }
                }

                $validator = Validator::make($request->all(), [
                    'business_location' => ['required', 'array', 'min:1'],
                    'business_location.*' => [
                        'integer',
                        Rule::exists('business_locations', 'id')->where('business_id', $business_id),
                    ],
                ]);
                if ($validator->fails()) {
                    return [
                        'success' => false,
                        'msg' => $validator->errors()->first(),
                    ];
                }
                $input['business_location'] = Category::normalizeBusinessLocationIds((array) $request->input('business_location'));
            } elseif ($request->has('business_location')) {
                $ids = Category::normalizeBusinessLocationIds((array) $request->input('business_location'));
                $input['business_location'] = empty($ids) ? null : $ids;
            } else {
                $input['business_location'] = null;
            }

            if (! empty($request->input('add_as_sub_cat')) && $request->input('add_as_sub_cat') == 1 && ! empty($request->input('parent_id'))) {
                $input['parent_id'] = $request->input('parent_id');
            } else {
                $input['parent_id'] = 0;
            }
            $input['business_id'] = $business_id;
            $input['created_by'] = $request->session()->get('user.id');

            if ($request->hasFile('icon')) {
                $dir = public_path('uploads/category_icons');
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                $filename = uniqid('cat_').'.'.$request->file('icon')->getClientOriginalExtension();
                $request->file('icon')->move($dir, $filename);
                $input['icon'] = 'uploads/category_icons/'.$filename;
            }

            $category = Category::create($input);
            $output = ['success' => true,
                'data' => $category,
                'msg' => __('category.added_success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Category  $category
     * @return \Illuminate\Http\Response
     */
    public function show(Category $category)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $category_type = $this->requestedTaxonomyType();
        if (in_array($category_type, ['hrm_department', 'hrm_designation'], true)) {
            Category::where('business_id', request()->session()->get('user.business_id'))
                ->where('category_type', $category_type)->findOrFail($id);
            return $this->hrmTaxonomyPage($category_type);
        }
        if ($category_type == 'product' && ! auth()->user()->can('category.update')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $category = Category::where('business_id', $business_id)->find($id);

            $module_category_data = $this->moduleUtil->getTaxonomyData($category_type);

            $parent_categories = Category::where('business_id', $business_id)
                                        ->where('parent_id', 0)
                                        ->where('category_type', $category_type)
                                        ->where('id', '!=', $id)
                                        ->pluck('name', 'id');
            $is_parent = false;

            if ($category->parent_id == 0) {
                $is_parent = true;
                $selected_parent = null;
            } else {
                $selected_parent = $category->parent_id;
            }

            $business_locations = BusinessLocation::forDropdown($business_id);

            return view('taxonomy.edit')
                ->with(compact('category', 'parent_categories', 'is_parent', 'selected_parent', 'module_category_data', 'business_locations'));
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if (request()->ajax()) {
            try {
                $input = $request->only(['name', 'description']);
                $business_id = $request->session()->get('user.business_id');

                $category = Category::where('business_id', $business_id)->findOrFail($id);

                if ($category->category_type == 'product' && ! auth()->user()->can('category.update')) {
                    abort(403, 'Unauthorized action.');
                }

                $category->name = $input['name'];
                $category->description = $input['description'];
                $category->short_code = $request->input('short_code');

                if (! empty($request->input('add_as_sub_cat')) && $request->input('add_as_sub_cat') == 1 && ! empty($request->input('parent_id'))) {
                    $category->parent_id = $request->input('parent_id');
                } else {
                    $category->parent_id = 0;
                }
                if ($request->hasFile('icon')) {
                    $dir = public_path('uploads/category_icons');
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    $filename = uniqid('cat_').'.'.$request->file('icon')->getClientOriginalExtension();
                    $request->file('icon')->move($dir, $filename);
                    $category->icon = 'uploads/category_icons/'.$filename;
                }

                if ($category->category_type == 'product') {
                    $singleLoc = Category::singleBusinessLocationIdsOrEmpty($business_id);
                    if (count($singleLoc) === 1) {
                        $norm = Category::normalizeBusinessLocationIds((array) ($request->input('business_location') ?? []));
                        if (empty($norm)) {
                            $request->merge(['business_location' => $singleLoc]);
                        }
                    }

                    $validator = Validator::make($request->all(), [
                        'business_location' => ['required', 'array', 'min:1'],
                        'business_location.*' => [
                            'integer',
                            Rule::exists('business_locations', 'id')->where('business_id', $business_id),
                        ],
                    ]);
                    if ($validator->fails()) {
                        return [
                            'success' => false,
                            'msg' => $validator->errors()->first(),
                        ];
                    }
                    $category->business_location = Category::normalizeBusinessLocationIds((array) $request->input('business_location'));
                } elseif ($request->has('business_location')) {
                    $ids = Category::normalizeBusinessLocationIds((array) $request->input('business_location'));
                    $category->business_location = empty($ids) ? null : $ids;
                }

                $category->save();

                $output = ['success' => true,
                    'msg' => __('category.updated_success'),
                ];
            } catch (\Exception $e) {
                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

                $output = ['success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (request()->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');

                $category = Category::where('business_id', $business_id)->findOrFail($id);

                if ($category->category_type == 'product' && ! auth()->user()->can('category.delete')) {
                    abort(403, 'Unauthorized action.');
                }

                $category->delete();

                $output = ['success' => true,
                    'msg' => __('category.deleted_success'),
                ];
            } catch (\Exception $e) {
                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

                $output = ['success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    protected function hrmTaxonomyPage(string $category_type)
    {
        $business_id = request()->session()->get('user.business_id');
        $module_category_data = $this->moduleUtil->getTaxonomyData($category_type);
        $permitted = auth()->user()->permitted_locations();
        $department_data = [
            'records' => Category::where('business_id', $business_id)->where('category_type', $category_type)
                ->get()->map(fn ($row) => \App\Services\OfflineCategories::record($row))->values(),
            'locations' => BusinessLocation::where('business_id', $business_id)->Active()
                ->when($permitted !== 'all', fn ($query) => $query->whereIn('id', $permitted))
                ->get(['id', 'name', 'location_id'])->mapWithKeys(fn ($row) => [$row->id => $row->name.($row->location_id ? ' ('.$row->location_id.')' : '')]),
        ];

        $designation = $category_type === 'hrm_designation';
        return view($designation ? 'taxonomy.designations' : 'taxonomy.departments', [
            'module_category_data' => $module_category_data,
            $designation ? 'designation_data' : 'department_data' => $department_data,
        ]);
    }

    public function getCategoriesApi()
    {
        try {
            $api_token = request()->header('API-TOKEN');

            $api_settings = $this->moduleUtil->getApiSettings($api_token);

            $categories = Category::catAndSubCategories($api_settings->business_id);
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return $this->respondWentWrong($e);
        }

        return $this->respond($categories);
    }

    /**
     * get taxonomy index page
     * through ajax
     *
     * @return \Illuminate\Http\Response
     */
    public function getTaxonomyIndexPage(Request $request)
    {
        if (request()->ajax()) {
            $category_type = $this->requestedTaxonomyType();
            $module_category_data = $this->moduleUtil->getTaxonomyData($category_type);

            return view('taxonomy.ajax_index')
                ->with(compact('module_category_data', 'category_type'));
        }
    }
}
