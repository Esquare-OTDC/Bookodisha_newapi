<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Validator, Redirect, Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use PDF;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\PasswordRemQuestion;
use App\User;
use App\Country;
use App\State;
use App\City;
use App\Service;
use Session;
use App\MasterHotel;
use App\ServiceAttribute;
use App\AttributeValue;
use App\HotelRoom;
use App\HotelRoomPricing;
use App\HotelAvailability;
use App\OrderDetail;
use App\OrderMaster;
use App\MasterInventory;
use App\OrderLog;
use App\HotelSale;
use App\BlockedHotel;
use App\CustomerRefund;
use App\GstDetail;
use App\Coupon;
use App\EmailTemplate;
use App\GstTable;
use App\SubuserAccess;
use App\SmsTemplate;
use App\RoomAttribute;
use App\RoomAttributeValue;
use App\PropertyAccount;
use App\PaymentHistory;
use App\MmtRatePlans;
use App\BlockedMmtInventory;
use App\HotelEstimate;
use App\CleartripCredential;
use App\CtpHotelTable;
use App\CtpRatePlans;
use App\CtpRoomList;
use Illuminate\Support\Str;

class HotelController extends Controller
{

    public $site;
    public $frontendUrl;
    public $ecoStartDate;
    public $ecoInventoryDate;

    public function __construct()
    {
        $this->site = (env('APP_ENV') == 'local') ? env('TEST_URL') : env('APP_URL') . '/';
        $this->frontendUrl = (env('APP_ENV') == 'local') ? env('FRONTEND_TEST_URL') : env('FRONTEND_URL');
        $this->ecoStartDate = date("Y-m-d", strtotime("2025-07-03"));
        $this->ecoInventoryDate = date("Y-m-d", strtotime("2025-11-15"));

    }

    public function allHotels()
    {
        if (!(parent::checkViewPrivilege(7))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $Vendors = User::where('role', '2')->orderBy('company', 'asc')->pluck('company', 'id');

        return view('hotels.all-hotels', compact('Vendors'));
    }

    public function getHotelDetails(Request $request)
    {
        if (Auth::user()->access_type == 'superadmin') {
            $aColumns = array('id', 'vender_id', 'name', 'place', 'contact_email', 'contact_number', 'status');
        } else {
            $aColumns = array('id', 'name', 'place', 'contact_email', 'contact_number', 'status');
        }

        $sIndexColumn = "id";
        $sTable = "master_hotels";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY id DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vendor_condtition = $staff_condition = '';
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $vendor_condtition = ' AND vender_id = ' . $vender_id;
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $staff_condition = ' AND id in (' . implode(',', $SubuserAccess) . ')';
                }
            }
        }
        $sWhere = 'WHERE id != "" ' . $vendor_condtition . $staff_condition;
        $searchColumns = array('name', 'place');
        if (!empty($_POST['searchValue1']) || (!empty($_POST['searchValue2']) && !empty($_POST['searchValue3']))) {
            $condition1 = '';
            $condition2 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                $condition1 .= ' AND vender_id = "' . $_POST['searchValue1'] . '"';
            }
            if (!empty($_POST['searchValue2']) && !empty($_POST['searchValue3'])) {
                if (in_array($_POST['searchValue2'], $searchColumns)) {
                    $_POST['searchValue3'] = parent::cleanString($_POST['searchValue3']);
                    $condition2 .= ' AND ' . $_POST['searchValue2'] . ' LIKE "' . $_POST['searchValue3'] . '"';
                }
            }
            $sWhere .= $condition1 . $condition2;
        }

        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM   $sTable $sWhere $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();

            $User = User::find($aRow->vender_id);

            $row[] = '<div class="checkbox-fade fade-in-primary"><label><input type="checkbox" value="' . $aRow->id . '" class="itemcheck"><span class="cr"><i class="cr-icon icofont icofont-ui-check txt-primary"></i></span></label></div>';
            if (Auth::user()->access_type == 'superadmin') {
                $row[] = !empty($User) ? $User->company : 'N/A';
            }
            $row[] = $aRow->name;
            $row[] = $aRow->place;
            $row[] = $aRow->contact_email;
            $row[] = $aRow->contact_number;
            $row[] = ($aRow->status == 'publish') ? '<span style="text-transform: capitalize;font-size: 12px;color: #fff;background-color: #28a745;font-weight: 700;border-radius: 0.25rem;padding: 0.25em 0.4em;">Publish</span>' : '<span class="bg-warning" style="font-size: 12px;font-weight: 700;border-radius: 0.25rem;padding: 0.25em 0.4em;color: #fff;text-transform: capitalize;">' . $aRow->status . '</span>';

            $row[] = '<div class="btn-group">
                <button aria-expanded="false" data-toggle="dropdown" class="btn btn-info btn-xs btn-outline dropdown-toggle waves-effect waves-light" type="button">Action <span class="caret"></span></button>
                <ul role="menu" class="dropdown-menu">
                    <li><a href="' . url('hotel-edit', $aRow->id) . '">Edit Hotel</a></li>
                    <li><a href="' . url('manage-hotel-rooms', $aRow->id) . '">Manage Rooms</a></li>
                    <li><a href="javascript:void(0)" class="deleteHotel" data-id="' . $aRow->id . '">Delete</a></li>
                </ul>
            </div>';
            $output['data'][] = $row;
        }

        echo json_encode($output);
        exit;
    }

    public function hotelOprsn(Request $request)
    {
        if ($request->request_type == 'publish') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('master_hotels')->whereIn('id', $item_array)->update(['status' => 'publish', 'update_user' => Auth::user()->id]);
                DB::table('hotel_rooms')->whereIn('hotel_id', $item_array)->update(['status' => 'publish', 'update_user' => Auth::user()->id]);
                $responce['status'] = 1;
                $responce['message'] = 'Hotels publish successful.';
            }
        } elseif ($request->request_type == 'draft') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('master_hotels')->whereIn('id', $item_array)->update(['status' => 'draft', 'update_user' => Auth::user()->id]);
                DB::table('hotel_rooms')->whereIn('hotel_id', $item_array)->update(['status' => 'draft', 'update_user' => Auth::user()->id]);
                $responce['status'] = 1;
                $responce['message'] = 'Hotels moved to draft successfully.';
            }
        } elseif ($request->request_type == 'show_price') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('master_hotels')->whereIn('id', $item_array)->update(['show_price' => 1, 'update_user' => Auth::user()->id]);
                $responce['status'] = 1;
                $responce['message'] = 'Hotel price shown successfully.';
            }
        } elseif ($request->request_type == 'hide_price') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('master_hotels')->whereIn('id', $item_array)->update(['show_price' => 0, 'update_user' => Auth::user()->id]);
                $responce['status'] = 1;
                $responce['message'] = 'Hotels price hidden successfully.';
            }
        } elseif ($request->request_type == 'delete_hotel') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotel = MasterHotel::find($request->Id);
                if (!empty($MasterHotel)) {
                    $banner_image = public_path($MasterHotel->banner_image);
                    if (file_exists($banner_image) && !empty($MasterHotel->banner_image)) {
                        unlink($banner_image);
                    }
                    $feature_image = public_path($MasterHotel->feature_image);
                    if (file_exists($feature_image) && !empty($MasterHotel->feature_image)) {
                        unlink($feature_image);
                    }
                    $gallery = json_decode($MasterHotel->gallery, 1);
                    foreach ($gallery as $images) {
                        $image = public_path($images);
                        if (file_exists($image)) {
                            unlink($image);
                        }
                    }
                    $MasterHotel->delete();
                    $HotelRooms = HotelRoom::where('hotel_id', $MasterHotel->id)->get();
                    if (!empty($HotelRooms)) {
                        foreach ($HotelRooms as $rooms) {
                            $room_image = public_path($rooms->image);
                            if (file_exists($room_image) && !empty($rooms->image)) {
                                unlink($room_image);
                            }
                            $gallery = json_decode($rooms->gallery, 1);
                            foreach ($gallery as $images) {
                                $image = public_path($images);
                                if (file_exists($image)) {
                                    unlink($image);
                                }
                            }
                        }
                        HotelRoom::where('hotel_id', $MasterHotel->id)->delete();
                    }
                    MasterInventory::where('hotel_id', $MasterHotel->id)->delete();
                    BlockedHotel::where('hotel_id', $MasterHotel->id)->delete();
                    HotelAvailability::where('hotel_id', $MasterHotel->id)->delete();
                    HotelRoomPricing::where('hotel_id', $MasterHotel->id)->delete();
                    HotelSale::where('hotel_id', $MasterHotel->id)->delete();

                    $responce['status'] = 1;
                    $responce['message'] = 'Hotel deleted successfully.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invalid Hotel id.';
                }

                //                $item_array = json_decode($request->IdArray);
                //                $Ids = '(' . implode(",", $item_array) . ')';
                //                $update = DB::table('master_hotels')->whereIn('id', $item_array)->delete(); //select("DELETE FROM `master_hotels` WHERE id IN " . $Ids);
                //                $responce['status'] = 1;
                //                $responce['message'] = 'Hotels deleted successfully.';
            }
        } elseif ($request->request_type == 'delete_hotel_room') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $HotelRoom = HotelRoom::find($request->Id);
                if (!empty($HotelRoom)) {
                    $room_image = public_path($HotelRoom->image);
                    if (file_exists($room_image) && !empty($HotelRoom->image)) {
                        unlink($room_image);
                    }
                    $gallery = json_decode($HotelRoom->gallery, 1);
                    foreach ($gallery as $images) {
                        $image = public_path($images);
                        if (file_exists($image)) {
                            unlink($image);
                        }
                    }
                    $HotelRoom->delete();

                    MasterInventory::where('room_id', $HotelRoom->id)->delete();
                    HotelAvailability::where('room_id', $HotelRoom->id)->delete();
                    HotelRoomPricing::where('room_id', $HotelRoom->id)->delete();
                    HotelSale::where('room_id', $HotelRoom->id)->delete();

                    $responce['status'] = 1;
                    $responce['message'] = 'Room deleted successfully.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invalid room id.';
                }
            }
        } elseif ($request->request_type == 'publish-room') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('hotel_rooms')->whereIn('id', $item_array)->update(['status' => 'publish', 'update_user' => Auth::user()->id]);
                $responce['status'] = 1;
                $responce['message'] = 'Hotel rooms publish successful.';
            }
        } elseif ($request->request_type == 'draft-room') {
            if (!(parent::checkWritePrivilege(7))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('hotel_rooms')->whereIn('id', $item_array)->update(['status' => 'draft', 'update_user' => Auth::user()->id]);
                $responce['status'] = 1;
                $responce['message'] = 'Hotel rooms moved to draft successfully.';
            }
        } elseif ($request->request_type == 'delete-attribute') {
            if (!(parent::checkWritePrivilege(9))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('service_attributes')->whereIn('id', $item_array)->delete();
                $AttrTerms = AttributeValue::whereIn('attr_id', $item_array)->get();
                if (!empty($AttrTerms)) {
                    foreach ($AttrTerms as $terms) {
                        $image = public_path($terms->icon);
                        if (file_exists($image) && !empty($terms->icon)) {
                            unlink($image);
                        }
                    }
                }
                AttributeValue::whereIn('attr_id', $item_array)->delete();
                $responce['status'] = 1;
                $responce['message'] = 'Attributes deleted successfully.';
            }
        } elseif ($request->request_type == 'delete-attribute-term') {
            if (!(parent::checkWritePrivilege(9))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                $AttrTerms = AttributeValue::whereIn('id', $item_array)->get();
                if (!empty($AttrTerms)) {
                    foreach ($AttrTerms as $terms) {
                        $image = public_path($terms->icon);
                        if (file_exists($image) && !empty($terms->icon)) {
                            unlink($image);
                        }
                    }
                }
                AttributeValue::whereIn('id', $item_array)->delete();
                $responce['status'] = 1;
                $responce['message'] = 'Attribute terms deleted successfully.';
            }
        } elseif ($request->request_type == 'save-attribute-changes') {
            if (!(parent::checkWritePrivilege(9))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $ServiceSttribute = ServiceAttribute::find($request->Id);
                $ServiceSttribute->name = $request->attrName;
                //                $ServiceSttribute->status = $request->attrStatus;
                if ($ServiceSttribute->save()) {
                    $responce['status'] = 1;
                    $responce['message'] = 'Changes saved successfully.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to save cheanges.';
                }
            }
        } elseif ($request->request_type == 'save-terms-changes') {
            if (!(parent::checkWritePrivilege(9))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                //                print_r($request->all());exit;
                $AttributeTerm = AttributeValue::find($request->id);
                if (!empty($AttributeTerm)) {
                    $validate = Validator::make($request->all(), [
                        'name' => 'required|string',
                        //                        'attrStatus' => 'required|string',
                        'icon' => 'mimes:jpeg,png,jpg',
                    ]);
                    if ($validate->fails()) {
                        $errors = $validate->errors();
                        $responce['status'] = 0;
                        if ($errors->has('name')) {
                            $responce['message'] = $errors->first('name');
                        } elseif ($errors->has('attrStatus')) {
                            $responce['message'] = $errors->first('attrStatus');
                        } elseif ($errors->has('icon')) {
                            $responce['message'] = $errors->first('icon');
                        }
                    } else {
                        $UploadDir = 'images/attributes/';
                        if ($request->hasFile('icon')) {
                            if ($request->file('icon')->isValid()) {
                                $img = public_path($AttributeTerm->icon);
                                if (file_exists($img) && !empty($AttributeTerm->icon)) {
                                    unlink($img);
                                }
                                $filenameWithExt = str_replace(' ', '-', $request->file('icon')->getClientOriginalName());
                                $icon = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->icon->extension();
                                $request->icon->move(public_path($UploadDir), $icon);
                                $AttributeTerm->icon = $UploadDir . $icon;
                            }
                        }
                        $AttributeTerm->name = $request->name;
                        //                        $AttributeTerm->status = $request->attrStatus;

                        $AttributeTerm->save();
                        $responce['status'] = 1;
                        $responce['message'] = 'Changes saved successfully.';
                    }
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invalid attribute id.';
                }
            }
        } elseif ($request->request_type == 'save-room-attribute') {
            if (!(parent::checkWritePrivilege(80))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $ServiceSttribute = RoomAttribute::find($request->Id);
                $ServiceSttribute->name = $request->attrName;
                //                $ServiceSttribute->status = $request->attrStatus;
                if ($ServiceSttribute->save()) {
                    $responce['status'] = 1;
                    $responce['message'] = 'Changes saved successfully.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to save cheanges.';
                }
            }
        } elseif ($request->request_type == 'save-room-terms-changes') {
            if (!(parent::checkWritePrivilege(80))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $AttributeTerm = RoomAttributeValue::find($request->id);
                if (!empty($AttributeTerm)) {
                    $validate = Validator::make($request->all(), [
                        'name' => 'required|string',
                        //                        'attrStatus' => 'required|string',
                        //                        'icon' => 'mimes:jpeg,png,jpg',
                    ]);
                    if ($validate->fails()) {
                        $errors = $validate->errors();
                        $responce['status'] = 0;
                        if ($errors->has('name')) {
                            $responce['message'] = $errors->first('name');
                        } elseif ($errors->has('attrStatus')) {
                            $responce['message'] = $errors->first('attrStatus');
                        } elseif ($errors->has('icon')) {
                            $responce['message'] = $errors->first('icon');
                        }
                    } else {
                        //                        $UploadDir = 'images/attributes/';
                        //                        if ($request->hasFile('icon')) {
                        //                            if ($request->file('icon')->isValid()) {
                        //                                $img = public_path($AttributeTerm->icon);
                        //                                if (file_exists($img) && !empty($AttributeTerm->icon)) {
                        //                                    unlink($img);
                        //                                }
                        //                                $filenameWithExt = $request->file('icon')->getClientOriginalName();
                        //                                $icon = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->icon->extension();
                        //                                $request->icon->move(public_path($UploadDir), $icon);
                        //                                $AttributeTerm->icon = $UploadDir . $icon;
                        //                            }
                        //                        }
                        $AttributeTerm->name = $request->name;
                        //                        $AttributeTerm->status = $request->attrStatus;

                        $AttributeTerm->save();
                        $responce['status'] = 1;
                        $responce['message'] = 'Changes saved successfully.';
                    }
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invalid attribute id.';
                }
            }
        } elseif ($request->request_type == 'delete-room-attribute') {
            if (!(parent::checkWritePrivilege(80))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('room_attributes')->whereIn('id', $item_array)->delete();
                DB::table('room_attribute_values')->whereIn('attr_id', $item_array)->delete();

                $responce['status'] = 1;
                $responce['message'] = 'Attributes deleted successfully.';
            }
        } elseif ($request->request_type == 'delete-room-attribute-term') {
            if (!(parent::checkWritePrivilege(80))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                RoomAttributeValue::whereIn('id', $item_array)->delete();

                $responce['status'] = 1;
                $responce['message'] = 'Attribute terms deleted successfully.';
            }
        } elseif ($request->request_type == 'get_hotel_rooms') {
            $HotelRoom = HotelRoom::where('hotel_id', $request->hotelId)->get();
            if (!empty($HotelRoom)) {
                $rooms = '';
                foreach ($HotelRoom as $value) {
                    $rooms .= '<option value="' . $value['id'] . '">' . $value['title'] . '</option>';
                }
                echo $rooms;
                exit;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'get_hotel_rooms_active') {
            $HotelRoom = HotelRoom::where(['hotel_id' => $request->hotelId, 'status' => 'publish'])->get();
            if (!empty($HotelRoom)) {
                $rooms = '';
                foreach ($HotelRoom as $value) {
                    $rooms .= '<option value="' . $value['id'] . '">' . $value['title'] . '</option>';
                }
                echo $rooms;
                exit;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'get_hotel_rooms_active_quantity') {
            $HotelRoom = HotelRoom::where(['hotel_id' => $request->hotelId, 'status' => 'publish'])->get();
            if (!empty($HotelRoom)) {
                $rooms = '';
                foreach ($HotelRoom as $value) {
                    $rooms .= '<option value="' . $value['id'] . '">' . $value['title'] .' ('. $value['quantity'] .')</option>';
                }
                echo $rooms;
                exit;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'get_room_list') {
            $HotelRoom = HotelRoom::where('hotel_id', $request->hotelId)->pluck('title', 'id');
            if (!empty($HotelRoom)) {
                $responce['status'] = 1;
                $responce['rooms'] = $HotelRoom;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'get_room_list_active') {
            $HotelRoom = HotelRoom::where(['hotel_id' => $request->hotelId, 'status' => 'publish'])->pluck('title', 'id');
            if (!empty($HotelRoom)) {
                $responce['status'] = 1;
                $responce['rooms'] = $HotelRoom;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'delete-blocked-room') {
            if (!(parent::checkWritePrivilege(12))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $BlockedData = HotelAvailability::find($request->Id);
                if (!empty($BlockedData)) {
                    if ($BlockedData->block_date >= date("Y-m-d")) {
                        $MasterInventory = MasterInventory::where(['room_id' => $BlockedData->room_id, 'date' => $BlockedData->block_date])->first();
                        $MasterInventory->total_available += $BlockedData->quantity;
                        $MasterInventory->total_blocked -= $BlockedData->quantity;
                        $MasterInventory->save();
                        // parent::updateMmtInventory($BlockedData->vendor_id, $BlockedData->hotel_id);
                    }
                    $BlockedData->delete();

                    $responce['status'] = 1;
                    $responce['message'] = 'Delete successful.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to delete data.';
                }
            }
        } elseif ($request->request_type == 'delete-blocked-hotel') {
            if (!(parent::checkWritePrivilege(12))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $BlockedData = BlockedHotel::find($request->Id);
                if (!empty($BlockedData)) {
                    $rooms = explode(',', $BlockedData->rooms);
                    // parent::updateMmtInventory($BlockedData->vendor_id, $BlockedData->hotel_id);
                    $MasterHotel = MasterHotel::find($BlockedData->hotel_id);
                    $MasterInventory = MasterInventory::where('date', date("Y-m-d", strtotime($BlockedData->block_date)))->whereIn('room_id', $rooms)->get();
                    if (!empty($MasterInventory)) {
                        foreach($MasterInventory as $inventory) {
                            $HotelRoom = HotelRoom::find($inventory->room_id);
                            if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $inventory->date)
                                            ->where('rooms', $inventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                            ->get()->toArray();
                                $closed = 'false';
                                if (!empty($BlockedMmt)) {
                                    $closed = 'true';
                                }
                                $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                            <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                <AvailRateUpdate locatorID="1">
                                                    <DateRange from="'. $inventory->date . '" to="' . $inventory->date .'"/>
                                                    <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $inventory->total_available .'" closed="'. $closed .'" />
                                                </AvailRateUpdate>
                                            </AvailRateUpdateRQ>';
                                DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $inventory->total_available ."', '". $inventory->date ."')");

                                DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $inventory->total_available ."', '". $inventory->date ."')");
                            }
                            if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                                $closed = "Open";
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                ->where('block_date', $inventory->date)
                                                ->where('rooms', $inventory->room_id)
                                                ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                                ->get()->toArray();
                                if (!empty($BlockedMmt)) {
                                    $closed = "Close";
                                }
                                $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                                if (!empty($InvRateplanData)) {
                                    // Availability
                                    $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                    <AvailStatusMessage BookingLimit="'. $inventory->total_available .'">
                                                        <StatusApplicationControl Start="'. $inventory->date .'" End="'. $inventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                        <RestrictionStatus Status="'. $closed .'" />
                                                    </AvailStatusMessage>
                                                </AvailStatusMessages>
                                            </OTA_HotelAvailNotifRQ>';
                                    DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $inventory->total_available ."', '". $inventory->date ."')");
                                }
                            }
                        }
                    }
                    $BlockedData->delete();

                    $responce['status'] = 1;
                    $responce['message'] = 'Delete successful.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to delete data.';
                }
            }
        } elseif ($request->request_type == 'change-room-status') {
            $Ids = $request->Id;
            $status = ($request->status == 1) ? 0 : 1;
            $update = DB::select("UPDATE `hotel_availability` SET `status` = " . $status . " WHERE `id` =" . $Ids);
            $responce['status'] = 1;
        } elseif ($request->request_type == 'delete-hotel-pricing') {
            if (!(parent::checkWritePrivilege(11))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $PricingData = DB::table('hotel_room_pricing')->where('price_plan', $request->plan)->first();
                if (!empty($PricingData)) {
                    $MasterHotel = MasterHotel::find($PricingData->hotel_id);
                    $HotelRoom = HotelRoom::find($PricingData->room_id);
                    $check_date = explode(' - ', $PricingData->end_date);
                    $start_date = date("Y-m-d", strtotime($check_date[0]));
                    $end_date = date("Y-m-d", strtotime($check_date[1]));
                    $MasterInventory = MasterInventory::where(['room_id' => $PricingData->room_id])
                                    ->whereBetween('date', [$start_date, $end_date])
                                    ->get();
                    if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id) && !empty($MasterInventory)) {
                        foreach ($MasterInventory as $inventory) {
                            $DataToSend = '';
                            $InvRateplanData = MmtRatePlans::where(['room_type_code' => $HotelRoom->mmt_room_id, 'is_active' => 'true'])->first();
                            if (!empty($InvRateplanData)) {
                                if ($InvRateplanData->rate_plan_code && $HotelRoom->adults > 0) {

                                    $DataToSend .= '<Rate currencyCode="INR" code="'. $InvRateplanData->rate_plan_code .'" rateType="b2c">
                                                <PerOccupancyRates>';
                                    if ($HotelRoom->adults > 1) {
                                        for ($j = 1; $j <= $HotelRoom->adults; $j++) {
                                            $DataToSend .= '<PerOccupancy occupancy="'. $j .'" rate="'. $HotelRoom->price .'" />';
                                        }
                                    } elseif ($HotelRoom->adults == 1) {
                                        $DataToSend .= '<PerOccupancy occupancy="1" rate="' . $HotelRoom->price . '" />';
                                    }
                                    $DataToSend .= '</PerOccupancyRates>';
                                    if ($HotelRoom->extra_bed_allowed > 0 && $HotelRoom->extra_bed_price > 0) {
                                        $DataToSend .= '<AdditionalGuestRates>
                                                            <AdditionalGuestRate type="Adult" rate="' . $HotelRoom->extra_bed_price . '" />
                                                            <AdditionalGuestRate type="Child" ageRange="1" rate="0" />
                                                            <AdditionalGuestRate type="Child" ageRange="2" rate="'. $HotelRoom->extra_bed_price .'" />
                                                            <AdditionalGuestRate type="Child" ageRange="3" rate="'. $HotelRoom->extra_bed_price .'" />
                                                        </AdditionalGuestRates>';
                                    }
                                    $DataToSend .= '</Rate>';
                                }
                            }
                            if (!empty($DataToSend)) {
                                $closed = "false";
                                $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $inventory->date])
                                                ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                                ->first();
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                ->where('block_date', $inventory->date)
                                                ->where('rooms', $inventory->room_id)
                                                ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                                ->get()->toArray();
                                if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                    $closed = "true";
                                }
                                $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                            <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                <AvailRateUpdate locatorID="1">
                                                    <DateRange from="'. $inventory->date . '" to="' . $inventory->date .'"/>
                                                    <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $inventory->total_available .'" closed="'. $closed .'" />
                                                    '. $DataToSend .'
                                                </AvailRateUpdate>
                                            </AvailRateUpdateRQ>';
                                DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_hotel_pricing', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $inventory->total_available ."', '". $inventory->date ."')");

                                DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_hotel_pricing', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $inventory->total_available ."', '". $inventory->date ."')");
                            }
                        }
                    }
                    if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id) && !empty($MasterInventory)) {
                        $DataToSend = '';
                        $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                        if (!empty($InvRateplanData)) {
                            foreach ($MasterInventory as $inventory) {
                                $base_plan = $additional_plan = '';
                                if ($HotelRoom->adults > 1) {
                                    for ($j = 1; $j <= $HotelRoom->adults; $j++) {
                                        $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="'. $j .'" AmountBeforeTax="'. $HotelRoom->price .'"/>';
                                    }
                                } elseif ($HotelRoom->adults == 1) {
                                    $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="1" AmountBeforeTax="'. $HotelRoom->price .'"/>';
                                }
                                if ($HotelRoom->extra_bed_allowed > 0 && $HotelRoom->extra_bed_price > 0) {
                                    $additional_plan .= '<AdditionalGuestAmounts>
                                                            <AdditionalGuestAmount AgeQualifyingCode="10" Amount="'. $HotelRoom->extra_bed_price .'"/>
                                                            <AdditionalGuestAmount AgeQualifyingCode="8" Amount="'. $HotelRoom->extra_bed_price .'"/>
                                                            <AdditionalGuestAmount AgeQualifyingCode="6" Amount="0"/>
                                                        </AdditionalGuestAmounts>';
                                }
                                $xml = '<OTA_HotelRateAmountNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                            <RateAmountMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                <RateAmountMessage>
                                                    <StatusApplicationControl Start="'. $inventory->date .'" End="'. $inventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                    <Rates>
                                                        <Rate>
                                                            <BaseByGuestAmts>
                                                                '. $base_plan .'
                                                            </BaseByGuestAmts>
                                                            '. $additional_plan .'
                                                        </Rate>
                                                    </Rates>
                                                </RateAmountMessage>
                                            </RateAmountMessages>
                                        </OTA_HotelRateAmountNotifRQ>';

                                DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_hotel_pricing', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $inventory->total_available ."', '". $inventory->date ."')");
                            }
                        }
                    }
                }
                DB::table('hotel_room_pricing')->where('price_plan', $request->plan)->delete();
                $responce['status'] = 1;
                $responce['message'] = 'Delete successful.';
            }
        } elseif ($request->request_type == 'get_hotels_by_city') {

            $MasterHotelQuery = DB::table('master_hotels')
                ->where('place', $request->City)
                ->where('status', 'publish');
            if (Auth::user()->access_type == 'vendor') {
                $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                $MasterHotelQuery->where('vender_id', $vendor_id);
                if ((Auth::user()->role == 3)) {
                    $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                    if (!empty($SubuserAccess)) {
                        $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                    }
                }
            }
            $Hotels = $MasterHotelQuery->get();
            if (!empty($Hotels)) {
                $data = '<option value="">Select Hotel</option>';
                foreach ($Hotels as $value) {
                    $data .= '<option value="' . $value->name . '~' . $value->id . '">' . $value->name . '</option>';
                }
                $responce['status'] = 1;
                $responce['data'] = $data;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'get_states_country') {
            $States = State::where('country_id', $request->countryId)->orderBy('name', 'asc')->pluck('name', 'id');
            if (!empty($States)) {
                $data = '<option value="">Select State</option>';
                foreach ($States as $key => $value) {
                    $data .= '<option value="' . $value . '~' . $key . '">' . $value . '</option>';
                }
                $responce['status'] = 1;
                $responce['data'] = $data;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'get_city_state') {
            $Cities = City::where('state_id', $request->stateId)->orderBy('name', 'asc')->pluck('name', 'id');
            if (!empty($Cities)) {
                $data = '<option value="">Select City</option>';
                foreach ($Cities as $key => $value) {
                    $data .= '<option value="' . $value . '">' . $value . '</option>';
                }
                $responce['status'] = 1;
                $responce['data'] = $data;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No rooms available';
            }
        } elseif ($request->request_type == 'check_room_availability') {
            $chko_date = ($request->checkinDate == $request->checkoutDate) ? date("Y-m-d", strtotime($request->checkoutDate)) : date("Y-m-d", strtotime($request->checkoutDate  . '-1 days'));
            $BlockedHotel = BlockedHotel::where('hotel_id', $request->hotelId)
                ->whereBetween('block_date', [date("Y-m-d", strtotime($request->checkinDate)), $chko_date])
                ->pluck('rooms')->toArray();
            $BlockedRooms = array();
            if (!empty($BlockedHotel)) {
                $BlockedRoomsStr = implode(",", $BlockedHotel);
                $BlockedRooms = explode(",", $BlockedRoomsStr);
                $BlockedRooms = array_unique($BlockedRooms);
            }
            // if (!empty($BlockedHotel)) {
            //     $responce['status'] = 0;
            //     $responce['message'] = 'Rooms not available';
            //     $responce['message1'] = $BlockedHotel;
            // } else {
            $difference = strtotime($request->checkoutDate) - strtotime($request->checkinDate);
            $days = ($request->checkinDate == $request->checkoutDate) ? 1 : round($difference / (60 * 60 * 24));

            $CustomRooms = HotelRoom::where(['hotel_id' => $request->hotelId, 'status' => 'publish'])->get()->toArray();
            foreach ($CustomRooms as $key => $room) {
                if (!empty($BlockedRooms) && in_array($room['id'], $BlockedRooms)) {
                    unset($CustomRooms[$key]);
                    continue;
                }
                $room_quantity = array();
                for ($i = 0; $i < $days; $i++) {
                    $checkDate = date("Y-m-d", strtotime($request->checkinDate . ' + ' . $i . ' days'));
                    $MasterInventory = MasterInventory::where(["date" => $checkDate, 'room_id' => $room['id']])->first();
                    if ($request->bookFrom == 'live') {
                        $total_available = !empty($MasterInventory) ? $MasterInventory->total_available : 0;
                        if ($total_available < 1) {
                            unset($CustomRooms[$key]);
                            continue 2;
                        } else {
                            array_push($room_quantity, $total_available);
                        }
                    } else {
                        $total_available = !empty($MasterInventory) ? $MasterInventory->total_blocked : 0;
                        if ($total_available < 1) {
                            unset($CustomRooms[$key]);
                            continue 2;
                        } else {
                            array_push($room_quantity, $total_available);
                        }
                    }
                }
                $CustomRooms[$key]['quantity'] = $room['quantity'] = min($room_quantity);
                $customer_price = 0;
                if ($request->checkinDate != '') {
                    $CustomRooms[$key]['actual_price'] = $CustomRooms[$key]['price'] * $days;
                    $RoomPricing = HotelRoomPricing::where('room_id', $room['id'])
                        ->whereBetween('start_date', [date("Y-m-d", strtotime($request->checkinDate)), date("Y-m-d", strtotime($request->checkoutDate))])
                        ->get()->toArray();
                    $Pricing_data = array();
                    if (!empty($RoomPricing)) {
                        foreach ($RoomPricing as $pricing) {
                            $Pricing_data[$pricing['start_date']] = $pricing;
                        }
                    }
                    $pricing_array = array();
                    for ($i = 0; $i < $days; $i++) {
                        $date = date("Y-m-d", strtotime($request->checkinDate . ' + ' . $i . ' days'));
                        if (!empty($Pricing_data) && array_key_exists($date, $Pricing_data)) {
                            $offer_value = $Pricing_data[$date]['offer_percentage']; //($CustomRooms[$key]['price'] * ($Pricing_data[$date]['offer_percentage'] / 100));
                            $calculated_price = 0;
                            if ($Pricing_data[$date]['offer_type'] == 'plus') {
                                $calculated_price = floatval($CustomRooms[$key]['price'] + $offer_value);
                            } else {
                                $calculated_price = floatval($CustomRooms[$key]['price'] - $offer_value);
                            }
                            $customer_price += $calculated_price;
                            $pricing_array[$date] = array('actual_price' => $CustomRooms[$key]['price'], 'price' => $calculated_price, 'offer_value' => $offer_value);
                        } else {
                            $customer_price += $CustomRooms[$key]['price'];
                            $pricing_array[$date] = array('actual_price' => $CustomRooms[$key]['price'], 'price' => $CustomRooms[$key]['price'], 'offer_value' => 0);
                        }
                    }
                }
                $CustomRooms[$key]['price'] = $customer_price;
                $CustomRooms[$key]['pricing_details'] = array_merge($pricing_array);
                $CustomRooms[$key]['days'] = $days;

                $bed_option = array();
                $max_bed = $room['adults'] + $room['children'] + $room['extra_bed_allowed'];
                $minAdult = $room['adults'];
                $maxLoop = $inLoop = (($max_bed - $minAdult) < $minAdult) ? $minAdult : $max_bed - $minAdult;
                $count = 1;
                while ($count < $room['adults']) {
                    $bed_option[] = array('adult' => $count, 'child' => 0, 'extra' => 0, 'price' => $customer_price, 'sts' => 0);
                    $count++;
                }

                for ($i = 0; $i <= $maxLoop; $i++) {
                    for ($j = 0; $j <= $inLoop; $j++) {
                        $exbed = 0;
                        if ($j == 0) {
                            $exbed = ($minAdult > $room['adults']) ? $minAdult - $room['adults'] : 0;
                        } else {
                            if (($minAdult > $room['adults']) && ($j > $room['children'])) {
                                $exbed = ($minAdult + $j) - ($room['adults'] + $room['children']);
                            } elseif ($j > $room['children']) {
                                $exbed = $j - $room['children'];
                            } elseif ($minAdult > $room['adults']) {
                                $exbed = $minAdult - $room['adults'];
                            }
                        }
                        if ((($minAdult + $j) <= $max_bed) && $minAdult <= ($room['adults'] + $room['extra_bed_allowed'])) {
                            $listPrice = $customer_price + ($exbed * $room['extra_bed_price'] * $days);
                            $status = ($j > 0 && $exbed > 0) ? 1 : 0;
                            $bed_option[] = array('adult' => $minAdult, 'child' => $j, 'extra' => $exbed, 'price' => $listPrice, 'sts' => $status);
                        }
                    }
                    $minAdult++;
                    $inLoop = $max_bed - $minAdult;
                }
                $CustomRooms[$key]['guestdata'] = $bed_option;
            }
            if (!empty($CustomRooms)) {
                $GSTData = GstDetail::pluck('value', 'name');
                $responce['gst_data'] = $GSTData;
                $MasterHotel = MasterHotel::find($request->hotelId);
                $responce['gstApplicable'] = $MasterHotel->gst_applicable;
                $responce['service_chagre'] = $MasterHotel->service_fee;
                $HotelRooms = array_merge($CustomRooms);
                $responce['status'] = 1;
                $responce['data'] = $HotelRooms;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'Rooms not available';
            }
            // }
        } elseif ($request->request_type == 'check_all_room_availability') {

            $difference = strtotime($request->checkoutDate) - strtotime($request->checkinDate);
            $days = ($request->checkinDate == $request->checkoutDate) ? 1 : round($difference / (60 * 60 * 24));

            $CustomRooms = HotelRoom::where(['hotel_id' => $request->hotelId, 'status' => 'publish'])->get()->toArray();
            foreach ($CustomRooms as $key => $room) {
                if (!empty($BlockedRooms) && in_array($room['id'], $BlockedRooms)) {
                    unset($CustomRooms[$key]);
                    continue;
                }
                // $room_quantity = array();
                // for ($i = 0; $i < $days; $i++) {
                //     $checkDate = date("Y-m-d", strtotime($request->checkinDate . ' + ' . $i . ' days'));
                //     $MasterInventory = MasterInventory::where(["date" => $checkDate, 'room_id' => $room['id']])->first();
                //     if ($request->bookFrom == 'live') {
                //         $total_available = !empty($MasterInventory) ? $MasterInventory->total_available : 0;
                //         if ($total_available < 1) {
                //             unset($CustomRooms[$key]);
                //             continue 2;
                //         } else {
                //             array_push($room_quantity, $total_available);
                //         }
                //     } else {
                //         $total_available = !empty($MasterInventory) ? $MasterInventory->total_blocked : 0;
                //         if ($total_available < 1) {
                //             unset($CustomRooms[$key]);
                //             continue 2;
                //         } else {
                //             array_push($room_quantity, $total_available);
                //         }
                //     }
                // }
                // $CustomRooms[$key]['quantity'] = $room['quantity'] = min($room_quantity);
                $customer_price = 0;
                if ($request->checkinDate != '') {
                    $CustomRooms[$key]['actual_price'] = $CustomRooms[$key]['price'] * $days;
                    $RoomPricing = HotelRoomPricing::where('room_id', $room['id'])
                        ->whereBetween('start_date', [date("Y-m-d", strtotime($request->checkinDate)), date("Y-m-d", strtotime($request->checkoutDate))])
                        ->get()->toArray();
                    $Pricing_data = array();
                    if (!empty($RoomPricing)) {
                        foreach ($RoomPricing as $pricing) {
                            $Pricing_data[$pricing['start_date']] = $pricing;
                        }
                    }
                    $pricing_array = array();
                    for ($i = 0; $i < $days; $i++) {
                        $date = date("Y-m-d", strtotime($request->checkinDate . ' + ' . $i . ' days'));
                        if (!empty($Pricing_data) && array_key_exists($date, $Pricing_data)) {
                            $offer_value = $Pricing_data[$date]['offer_percentage']; //($CustomRooms[$key]['price'] * ($Pricing_data[$date]['offer_percentage'] / 100));
                            $calculated_price = 0;
                            if ($Pricing_data[$date]['offer_type'] == 'plus') {
                                $calculated_price = floatval($CustomRooms[$key]['price'] + $offer_value);
                            } else {
                                $calculated_price = floatval($CustomRooms[$key]['price'] - $offer_value);
                            }
                            $customer_price += $calculated_price;
                            $pricing_array[$date] = array('actual_price' => $CustomRooms[$key]['price'], 'price' => $calculated_price, 'offer_value' => $offer_value);
                        } else {
                            $customer_price += $CustomRooms[$key]['price'];
                            $pricing_array[$date] = array('actual_price' => $CustomRooms[$key]['price'], 'price' => $CustomRooms[$key]['price'], 'offer_value' => 0);
                        }
                    }
                }
                $CustomRooms[$key]['price'] = $customer_price;
                $CustomRooms[$key]['pricing_details'] = array_merge($pricing_array);
                $CustomRooms[$key]['days'] = $days;

                $bed_option = array();
                $max_bed = $room['adults'] + $room['children'] + $room['extra_bed_allowed'];
                $minAdult = $room['adults'];
                $maxLoop = $inLoop = (($max_bed - $minAdult) < $minAdult) ? $minAdult : $max_bed - $minAdult;

                $count = 1;
                while ($count < $room['adults']) {
                    $bed_option[] = array('adult' => $count, 'child' => 0, 'extra' => 0, 'price' => $customer_price, 'sts' => 0);
                    $count++;
                }
                for ($i = 0; $i <= $maxLoop; $i++) {
                    for ($j = 0; $j <= $inLoop; $j++) {
                        $exbed = 0;
                        if ($j == 0) {
                            $exbed = ($minAdult > $room['adults']) ? $minAdult - $room['adults'] : 0;
                        } else {
                            if (($minAdult > $room['adults']) && ($j > $room['children'])) {
                                $exbed = ($minAdult + $j) - ($room['adults'] + $room['children']);
                            } elseif ($j > $room['children']) {
                                $exbed = $j - $room['children'];
                            } elseif ($minAdult > $room['adults']) {
                                $exbed = $minAdult - $room['adults'];
                            }
                        }
                        if ((($minAdult + $j) <= $max_bed) && $minAdult <= ($room['adults'] + $room['extra_bed_allowed'])) {
                            $listPrice = $customer_price + ($exbed * $room['extra_bed_price'] * $days);
                            $status = ($j > 0 && $exbed > 0) ? 1 : 0;
                            $bed_option[] = array('adult' => $minAdult, 'child' => $j, 'extra' => $exbed, 'price' => $listPrice, 'sts' => $status);
                        }
                    }
                    $minAdult++;
                    $inLoop = $max_bed - $minAdult;
                }
                $CustomRooms[$key]['guestdata'] = $bed_option;
            }
            if (!empty($CustomRooms)) {
                $GSTData = GstDetail::pluck('value', 'name');
                $responce['gst_data'] = $GSTData;
                $MasterHotel = MasterHotel::find($request->hotelId);
                $responce['gstApplicable'] = $MasterHotel->gst_applicable;
                $responce['service_chagre'] = $MasterHotel->service_fee;
                $HotelRooms = array_merge($CustomRooms);
                $responce['status'] = 1;
                $responce['data'] = $HotelRooms;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'Rooms not available';
            }
            // }
        } elseif ($request->request_type == 'calculate_all_gst') {
            $MasterHotel = MasterHotel::find($request->hotelId);
            if (!empty($MasterHotel)) {
                $room_details = json_decode($request->room_details, 1);
                $Pricing_data = json_decode($request->pricingData, 1);
                $checkin = date("Y-m-d", strtotime($request->checkIn));
                $checkout = date("Y-m-d", strtotime($request->checkOut));
                if ($checkin == $checkout) {
                    $days = 1;
                } else {
                    $difference = strtotime($checkout) - strtotime($checkin);
                    $days = round($difference / (60 * 60 * 24));
                }
                if ($MasterHotel->gst_applicable == 1) {
                    $GSTData = GstDetail::pluck('value', 'name')->toArray();
                    $GstTable = GstTable::where(['vendor_id' => $MasterHotel->vender_id, 'service_type' => 'hotel'])
                        ->orderBy('min_amount', 'asc')
                        ->pluck('gst', 'min_amount')->toArray();
                    $GstDetails = array();
                    if (!empty($GstTable)) {
                        foreach ($GstTable as $k => $gst) {
                            $GstDetails[$k] = json_decode($gst, 1);
                        }
                    } else {
                        $GstDetails[0] = $GSTData;
                    }
                    $GstMin = array_keys($GstDetails);
                }
                $GstShowData = $tax_array = array();
                $total_gst = $gross_price = $SubTotal = $extra_price = 0;

                foreach ($room_details as $value) {
                    $extra_bed_price = $value['extra_bed'] * $value['extra_bed_price'];
                    $extra_price += $extra_bed_price * $value['quantity'];
                    for ($i = 0; $i < $days; $i++) {
                        $checkInDate = date("Y-m-d", strtotime($checkin . ' + ' . $i . ' days'));
                        $checkOutDate = date("Y-m-d", strtotime($checkin . ' + ' . ($i + 1) . ' days'));
                        if ($checkin == $checkout) {
                            $checkOutDate = $checkInDate;
                        }
                        $price = ($Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price);
                        $qPrice = ($Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price) * $value['quantity'];
                        $SubTotal += $qPrice;
                        if ($MasterHotel->gst_applicable == 1) {
                            $filter_res = array_filter($GstMin, function ($n) use ($price) {
                                return $n <= $price;
                            });
                            if (!empty($filter_res)) {
                                $tempr = $GstDetails[end($filter_res)];
                                if (!empty($tax_array)) {
                                    foreach ($tempr as $g_name => $g_val) {
                                        $tax_amt = $qPrice * ($g_val / 100);
                                        $tax_array[$g_name] += $tax_amt;
                                    }
                                } else {
                                    foreach ($tempr as $g_name => $g_val) {
                                        $tax_amt = $qPrice * ($g_val / 100);
                                        $tax_array[$g_name] = $tax_amt;
                                    }
                                }
                            }
                        }
                    }
                }
                foreach ($tax_array as $key => $val) {
                    $GstShowData[] = [
                        'gst_name' => $key,
                        'gst_percentage' => $tempr[$key],
                        'gst_value' => ceil($val)
                    ];
                    $total_gst += ceil($val);
                }
                $responce['status'] = 1;
                $responce['gst_data'] = $GstShowData;
                $responce['grossPrice'] = $responce['subTotalPrice'] = ceil($SubTotal);
                $responce['totalOrderPrice'] = ceil($SubTotal + $total_gst + $MasterHotel->service_fee);
                $responce['extra_price'] = $extra_price * $days;
            }
        } elseif ($request->request_type == 'verify_coupon_all') {
            // $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            // $coupons = Coupon::where(['service_type' => 'hotel', 'coupon_code' => $request->coupon_code, 'vendor_id' => $vendor_id])
            //     ->where('start_date', '<=', date("Y-m-d", strtotime($request->checkIn)))
            //     ->where('end_date', '>=', date("Y-m-d", strtotime($request->checkIn)))
            //     ->where('status', 'publish')
            //     ->first();
            // if (!empty($coupons)) {
            //     if ($coupons->frequency > $coupons->already_used && $coupons->min_order_amount <= $request->order_value) {
            //         $days = 0;
                    $coupon_data['coupon_value'] = $request->coupon_code;
                    $coupon_data = array(
                        'coupon_name' => 'Special Discount',
                        'coupon_code' => 'Special Discount',
                        'coupon_value' => $request->coupon_code
                    );

                    $MasterHotel = MasterHotel::find($request->hotelId);

                    $checkin = date("Y-m-d", strtotime($request->checkIn));
                    $checkout = date("Y-m-d", strtotime($request->checkOut));
                    if ($checkin == $checkout) {
                        $days = 1;
                    } else {
                        $difference = strtotime($checkout) - strtotime($checkin);
                        $days = round($difference / (60 * 60 * 24));
                    }
                    $room_details = json_decode($request->room_details, 1);
                    $Pricing_data = json_decode($request->pricingData, 1);
                    $extra_price = 0;
                    $GSTData = GstDetail::pluck('value', 'name')->toArray();
                    if ($MasterHotel->gst_applicable == 1) {
                        $GstTable = GstTable::where(['vendor_id' => $MasterHotel->vender_id, 'service_type' => 'hotel'])
                            ->orderBy('min_amount', 'asc')
                            ->pluck('gst', 'min_amount')->toArray();
                        $GstDetails = array();
                        if (!empty($GstTable)) {
                            foreach ($GstTable as $k => $gst) {
                                $GstDetails[$k] = json_decode($gst, 1);
                            }
                        } else {
                            $GstDetails[0] = $GSTData;
                        }
                        $GstMin = array_keys($GstDetails);
                    }

                    $GstShowData = $tax_array = array();
                    $total_gst = $total_coupon_amt = $SubTotal = $grossPrice = 0;
                    foreach ($room_details as $key => $value) {
                        $extra_bed_price = $value['extra_bed'] * $value['extra_bed_price'];
                        $extra_price += $extra_bed_price * $value['quantity'];
                        for ($i = 0; $i < $days; $i++) {
                            $checkInDate = date("Y-m-d", strtotime($checkin . ' + ' . $i . ' days'));
                            $checkOutDate = date("Y-m-d", strtotime($checkin . ' + ' . ($i + 1) . ' days'));
                            if ($checkin == $checkout) {
                                $checkOutDate = $checkInDate;
                            }

                            $only_room_price = ($Pricing_data[$value['id']][$checkInDate]['price'] * $value['quantity']);
                            $room_price = $Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price;
                            $qroom_price = (($Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price) * $value['quantity']);
                            $grossPrice += $qroom_price;
                            $coupon_amt = $only_room_price * ($coupon_data['coupon_value'] / 100);
                            $total_coupon_amt += $coupon_amt;
                            $qPrice = ($qroom_price) - $coupon_amt;
                            $price = ($qPrice / $value['quantity']);
                            $SubTotal += $qPrice;

                            // $price = ($Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price);
                            // $qPrice = ($Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price) * $value['quantity'];
                            // $SubTotal += $qPrice;

                            if ($MasterHotel->gst_applicable == 1) {
                                $filter_res = array_filter($GstMin, function ($n) use ($price) {
                                    return $n <= $price;
                                });
                                if (!empty($filter_res)) {
                                    $tempr = $GstDetails[end($filter_res)];
                                    if (!empty($tax_array)) {
                                        foreach ($tempr as $g_name => $g_val) {
                                            $tax_amt = $qPrice * ($g_val / 100);
                                            $tax_array[$g_name] += $tax_amt;
                                        }
                                    } else {
                                        foreach ($tempr as $g_name => $g_val) {
                                            $tax_amt = $qPrice * ($g_val / 100);
                                            $tax_array[$g_name] = $tax_amt;
                                        }
                                    }
                                }
                            }
                        }
                    }
                    foreach ($tax_array as $key => $val) {
                        $GstShowData[] = [
                            'gst_name' => $key,
                            'gst_percentage' => $tempr[$key],
                            'gst_value' => ceil($val)
                        ];
                        $total_gst += ceil($val);
                    }
                    $responce['status'] = 1;
                    $responce['gst_data'] = $GstShowData;
                    $responce['grossPrice'] = ceil($grossPrice);
                    $responce['extra_price'] = $extra_price * $days;
                    $responce['subTotalPrice'] = ceil($SubTotal);
                    $responce['discount_amount'] = ceil($total_coupon_amt);
                    $responce['totalOrderPrice'] = ceil($SubTotal + $total_gst + $MasterHotel->service_fee);
                    $responce['coupon_data'] = $coupon_data;
                // } else {
                //     $responce['status'] = 0;
                //     $responce['message'] = 'Coupon is not applicable.';
                // }
            // } else {
            //     $responce['status'] = 0;
            //     $responce['message'] = 'Invalid coupon code.';
            // }
        } elseif ($request->request_type == 'get_room_quantity') {
            $block_date = explode(" - ", $request->date);
            $start_date = date("Y-m-d", strtotime($block_date[0]));
            $end_date = date("Y-m-d", strtotime($block_date[1]));

            $OrderData = MasterInventory::where('room_id', $request->roomId)
                ->whereBetween('date', [$start_date, $end_date])
                ->pluck('total_available', 'date')->toArray();
            if (!empty($OrderData)) {
                $responce['status'] = 1;
                $responce['data'] = $OrderData;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'Unable to get inventory.';
            }
        } elseif ($request->request_type == 'get_availability_data') {
            $month = (strlen($request->month) == 1) ? '0' . $request->month : $request->month;
            $check_date = $request->year . '-' . $month;
            $HotelRoom = HotelRoom::find($request->roomId);
            $MasterInventory = MasterInventory::select('hotel_id', 'room_id', 'total_available', 'total_booked', 'date')
                ->where(['hotel_id' => $request->hotelId, 'room_id' => $request->roomId])
                ->where('date', 'like', $check_date . '%')
                ->get();
            if (!empty($MasterInventory)) {
                $available_data = array();
                foreach ($MasterInventory as $value) {
                    $BlockedHotel = BlockedHotel::where('hotel_id', $value->hotel_id)
                        ->where('block_date', date("Y-m-d", strtotime($value->date)))
                        ->whereRaw("find_in_set('" . $value->room_id . "',rooms)")
                        ->first();
                    if (!empty($BlockedHotel)) {
                        $value->total_available = 0;
                    }

                    $RoomPrice = $HotelRoom->price;
                    $RoomPricing = HotelRoomPricing::where('room_id', $request->roomId)->where('start_date', $value->date)->first();
                    if (!empty($RoomPricing)) {
                        if ($RoomPricing->offer_type == 'plus') {
                            $RoomPrice = floatval($RoomPrice + $RoomPricing->offer_percentage);
                        } else {
                            $RoomPrice = floatval($RoomPrice - $RoomPricing->offer_percentage);
                        }
                    }

                    array_push($available_data, array('title' => 'Available: ' . $value->total_available, 'color' => 'green', 'description' => 'Total Available', 'start' => $value->date));
                    array_push($available_data, array('title' => 'Booked: ' . $value->total_booked, 'color' => 'red', 'description' => 'Total Booked', 'start' => $value->date));
                    array_push($available_data, array('title' => 'Price: ' . $RoomPrice, 'color' => 'black', 'description' => 'Price', 'start' => $value->date));
                }
                $responce['status'] = 1;
                $responce['data'] = $available_data;
            } else {
                $responce['status'] = 0;
                $responce['data'] = [];
            }
        } elseif ($request->request_type == 'delete-hotel-sales') {
            if (!(parent::checkWritePrivilege(13))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $Ids = json_decode($request->Id, 1);
                DB::table('hotel_sales')->whereIn('id', $Ids)->delete();

                $responce['status'] = 1;
                $responce['message'] = 'Inventory will be started soon.';
            }
        } elseif ($request->request_type == 'verify_coupon') {
            $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $coupons = Coupon::where(['service_type' => 'hotel', 'coupon_code' => $request->coupon_code, 'vendor_id' => $vendor_id])
                    ->where('start_date', '<=', date("Y-m-d", strtotime($request->checkIn)))
                    ->where('end_date', '>=', date("Y-m-d", strtotime($request->checkIn)))
                    ->where('status', 'publish')
                    ->first();
            if (!empty($coupons)) {
                if ($coupons->frequency > $coupons->already_used && $coupons->min_order_amount <= $request->order_value) {
                    $room_details = json_decode($request->room_details, 1);
                    $Pricing_data = json_decode($request->pricingData, 1);
                    if (count($room_details) > 1 && $coupons->multi_usage == 0) {
                        $responce['status'] = 0;
                        $responce['message'] = 'Sorry, maximum 1 room can be booked by using this coupon.';
                    } else {
                        $coupon_data = array(
                            'coupon_name' => $coupons->coupon_name,
                            'coupon_code' => $coupons->coupon_code,
                            'coupon_value' => $coupons->coupon_amount
                        );
                        $days = 0;
                        $MasterHotel = MasterHotel::find($request->hotelId);

                        $checkin = date("Y-m-d", strtotime($request->checkIn));
                        $checkout = date("Y-m-d", strtotime($request->checkOut));
                        if ($checkin == $checkout) {
                            $days = 1;
                        } else {
                            $difference = strtotime($checkout) - strtotime($checkin);
                            $days = round($difference / (60 * 60 * 24));
                        }
                        $extra_price = 0;
                        $GSTData = GstDetail::pluck('value', 'name')->toArray();
                        if ($MasterHotel->gst_applicable == 1) {
                            $GstTable = GstTable::where(['vendor_id' => $MasterHotel->vender_id, 'service_type' => 'hotel'])
                                ->orderBy('min_amount', 'asc')
                                ->pluck('gst', 'min_amount')->toArray();
                            $GstDetails = array();
                            if (!empty($GstTable)) {
                                foreach ($GstTable as $k => $gst) {
                                    $GstDetails[$k] = json_decode($gst, 1);
                                }
                            } else {
                                $GstDetails[0] = $GSTData;
                            }
                            $GstMin = array_keys($GstDetails);
                        }
                        $GstShowData = $tax_array = array();
                        $total_gst = $total_coupon_amt = $SubTotal = $grossPrice = 0;
                        foreach ($room_details as $key => $value) {
                            $extra_bed_price = $value['extra_bed'] * $value['extra_bed_price'];
                            $extra_price += $extra_bed_price;
                            for ($i = 0; $i < $days; $i++) {
                                $checkInDate = date("Y-m-d", strtotime($checkin . ' + ' . $i . ' days'));
                                $checkOutDate = date("Y-m-d", strtotime($checkin . ' + ' . ($i + 1) . ' days'));
                                if ($checkin == $checkout) {
                                    $checkOutDate = $checkInDate;
                                }
                                $only_room_price = $Pricing_data[$value['id']][$checkInDate]['price'];
                                $room_price = $Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price;
                                $grossPrice += $room_price;
                                $coupon_amt = $only_room_price * ($coupon_data['coupon_value'] / 100);
                                $total_coupon_amt += $coupon_amt;
                                $price = ($room_price) - $coupon_amt;
                                $SubTotal += $price;
                                if ($MasterHotel->gst_applicable == 1) {
                                    $filter_res = array_filter($GstMin, function ($n) use ($price) {
                                        return $n <= $price;
                                    });
                                    if (!empty($filter_res)) {
                                        $tempr = $GstDetails[end($filter_res)];
                                        if (!empty($tax_array)) {
                                            foreach ($tempr as $g_name => $g_val) {
                                                $tax_amt = $price * ($g_val / 100);
                                                $tax_array[$g_name] += $tax_amt;
                                            }
                                        } else {
                                            foreach ($tempr as $g_name => $g_val) {
                                                $tax_amt = $price * ($g_val / 100);
                                                $tax_array[$g_name] = $tax_amt;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        foreach ($tax_array as $key => $val) {
                            $GstShowData[] = [
                                'gst_name' => $key,
                                'gst_percentage' => $tempr[$key],
                                'gst_value' => ceil($val)
                            ];
                            $total_gst += ceil($val);
                        }
                        $responce['status'] = 1;
                        $responce['gst_data'] = $GstShowData;
                        $responce['grossPrice'] = ceil($grossPrice);
                        $responce['extra_price'] = $extra_price * $days;
                        $responce['subTotalPrice'] = ceil($SubTotal);
                        $responce['discount_amount'] = ceil($total_coupon_amt);
                        $responce['totalOrderPrice'] = ceil($SubTotal + $total_gst + $MasterHotel->service_fee);
                        $responce['coupon_data'] = $coupon_data;
                    }
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Coupon is not applicable.';
                }
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'Invalid coupon code.';
            }
        } elseif ($request->request_type == 'calculate_gst') {
            $MasterHotel = MasterHotel::find($request->hotelId);
            if (!empty($MasterHotel)) {
                $room_details = json_decode($request->room_details, 1);
                $Pricing_data = json_decode($request->pricingData, 1);
                $checkin = date("Y-m-d", strtotime($request->checkIn));
                $checkout = date("Y-m-d", strtotime($request->checkOut));
                if ($checkin == $checkout) {
                    $days = 1;
                } else {
                    $difference = strtotime($checkout) - strtotime($checkin);
                    $days = round($difference / (60 * 60 * 24));
                }
                if ($MasterHotel->gst_applicable == 1) {
                    $GSTData = GstDetail::pluck('value', 'name')->toArray();
                    $GstTable = GstTable::where(['vendor_id' => $MasterHotel->vender_id, 'service_type' => 'hotel'])
                        ->orderBy('min_amount', 'asc')
                        ->pluck('gst', 'min_amount')->toArray();
                    $GstDetails = array();
                    if (!empty($GstTable)) {
                        foreach ($GstTable as $k => $gst) {
                            $GstDetails[$k] = json_decode($gst, 1);
                        }
                    } else {
                        $GstDetails[0] = $GSTData;
                    }
                    $GstMin = array_keys($GstDetails);
                }
                $GstShowData = $tax_array = array();
                $total_gst = $gross_price = $SubTotal = $extra_price = 0;

                foreach ($room_details as $value) {
                    $extra_bed_price = $value['extra_bed'] * $value['extra_bed_price'];
                    $extra_price += $extra_bed_price;
                    for ($i = 0; $i < $days; $i++) {
                        $checkInDate = date("Y-m-d", strtotime($checkin . ' + ' . $i . ' days'));
                        $checkOutDate = date("Y-m-d", strtotime($checkin . ' + ' . ($i + 1) . ' days'));
                        if ($checkin == $checkout) {
                            $checkOutDate = $checkInDate;
                        }
                        $price = $Pricing_data[$value['id']][$checkInDate]['price'] + $extra_bed_price;
                        $SubTotal += $price;
                        if ($MasterHotel->gst_applicable == 1) {
                            $filter_res = array_filter($GstMin, function ($n) use ($price) {
                                return $n <= $price;
                            });
                            if (!empty($filter_res)) {
                                $tempr = $GstDetails[end($filter_res)];
                                if (!empty($tax_array)) {
                                    foreach ($tempr as $g_name => $g_val) {
                                        $tax_amt = $price * ($g_val / 100);
                                        $tax_array[$g_name] += $tax_amt;
                                    }
                                } else {
                                    foreach ($tempr as $g_name => $g_val) {
                                        $tax_amt = $price * ($g_val / 100);
                                        $tax_array[$g_name] = $tax_amt;
                                    }
                                }
                            }
                        }
                    }
                }
                foreach ($tax_array as $key => $val) {
                    $GstShowData[] = [
                        'gst_name' => $key,
                        'gst_percentage' => $tempr[$key],
                        'gst_value' => ceil($val)
                    ];
                    $total_gst += ceil($val);
                }
                $responce['status'] = 1;
                $responce['gst_data'] = $GstShowData;
                $responce['grossPrice'] = $responce['subTotalPrice'] = ceil($SubTotal);
                $responce['totalOrderPrice'] = ceil($SubTotal + $total_gst + $MasterHotel->service_fee);
                $responce['extra_price'] = $extra_price * $days;
            }
        } elseif ($request->request_type == 'change_master_inventory') {
            if (!(parent::checkWritePrivilege(68))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterInventory = MasterInventory::find($request->inventoryId);
                if (!empty($MasterInventory)) {
                    $changeType = $request->changeType;
                    $changeQty = $request->changeQty;
                    $initial_qty = $total_available = 0;
                    if ($changeType == 'decrease') {
                        if ($changeQty > $MasterInventory->total_available) {
                            $responce['status'] = 0;
                            $responce['message'] = 'You can decrease maximum ' . $MasterInventory->total_available . ' number of rooms.';
                        } else {
                            $initial_qty = $MasterInventory->initial_quantity - $changeQty;
                            $total_available = $MasterInventory->total_available - $changeQty;
                        }
                    } else {
                        $initial_qty = $MasterInventory->initial_quantity + $changeQty;
                        $total_available = $MasterInventory->total_available + $changeQty;
                    }
                    if (!isset($responce['message'])) {
                        $MasterInventory->initial_quantity = $initial_qty;
                        $MasterInventory->total_available = $total_available;
                        $MasterInventory->save();

                        $MasterHotel = MasterHotel::find($MasterInventory->hotel_id);
                        $HotelRoom = HotelRoom::find($MasterInventory->room_id);

                        if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                            ->get()->toArray();
                            $closed = 'false';
                            if (!empty($BlockedMmt)) {
                                $closed = 'true';
                            }
                            $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                        <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                            <AvailRateUpdate locatorID="1">
                                                <DateRange from="'. $MasterInventory->date . '" to="' . $MasterInventory->date .'"/>
                                                <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                            </AvailRateUpdate>
                                        </AvailRateUpdateRQ>';
                            DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                            DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                        }
                        if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                            $closed = "Open";
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                            ->get()->toArray();
                            if (!empty($BlockedMmt)) {
                                $closed = "Close";
                            }
                            $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                            if (!empty($InvRateplanData)) {
                                // Availability
                                $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                            <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                    <StatusApplicationControl Start="'. $MasterInventory->date .'" End="'. $MasterInventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                    <RestrictionStatus Status="'. $closed .'" />
                                                </AvailStatusMessage>
                                            </AvailStatusMessages>
                                        </OTA_HotelAvailNotifRQ>';
                                DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                        }

                        $responce['status'] = 1;
                        $responce['message'] = 'Inventory updated successfully.';
                        // parent::updateMmtInventory($MasterInventory->vendor_id, $MasterInventory->hotel_id);
                    }
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invalid data input.';
                }
            }
        } elseif ($request->request_type == 'change_block_inventory') {
            if (!(parent::checkWritePrivilege(68))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterInventory = MasterInventory::find($request->inventoryId);
                if (!empty($MasterInventory)) {
                    $changeQty = $request->releaseQty;
                    $initial_qty = $total_available = 0;
                    if ($changeQty > $MasterInventory->total_blocked) {
                        $responce['status'] = 0;
                        $responce['message'] = 'You can release maximum ' . $MasterInventory->total_blocked . ' number of rooms.';
                    } elseif ($changeQty < 1) {
                        $responce['status'] = 0;
                        $responce['message'] = 'You can release minimum 1  room.';
                    } else {
                        $MasterInventory->total_available = $MasterInventory->total_available + $changeQty;
                        $MasterInventory->total_blocked = $MasterInventory->total_blocked - $changeQty;
                        $MasterInventory->save();

                        $MasterHotel = MasterHotel::find($MasterInventory->hotel_id);
                        $HotelRoom = HotelRoom::find($MasterInventory->room_id);

                        if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                            ->get()->toArray();
                            $closed = 'false';
                            if (!empty($BlockedMmt)) {
                                $closed = 'true';
                            }
                            $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                        <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                            <AvailRateUpdate locatorID="1">
                                                <DateRange from="'. $MasterInventory->date . '" to="' . $MasterInventory->date .'"/>
                                                <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                            </AvailRateUpdate>
                                        </AvailRateUpdateRQ>';
                            DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                            DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                        }
                        if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                            $closed = "Open";
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                            ->get()->toArray();
                            if (!empty($BlockedMmt)) {
                                $closed = "Close";
                            }
                            $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                            if (!empty($InvRateplanData)) {
                                // Availability
                                $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                            <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                    <StatusApplicationControl Start="'. $MasterInventory->date .'" End="'. $MasterInventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                    <RestrictionStatus Status="'. $closed .'" />
                                                </AvailStatusMessage>
                                            </AvailStatusMessages>
                                        </OTA_HotelAvailNotifRQ>';
                                DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                        }

                        $responce['status'] = 1;
                        $responce['message'] = 'Inventory updated successfully.';
                        // parent::updateMmtInventory($MasterInventory->vendor_id, $MasterInventory->hotel_id);
                    }
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invalid data input.';
                }
            }
        } elseif ($request->request_type == 'export_hotel_mis_report') {
            if (!(parent::checkWritePrivilege(71))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();
                $hotelIds = array_keys($MasterHotel);

                $start_date = date("Y-m-d", strtotime($request->startDate));
                $end_date = date("Y-m-d", strtotime($request->endDate));

                $MisData = array();
                $AllAvailable = $AllBooked = 0;
                foreach ($MasterHotel as $key => $value) {
                    $HotelRoom = HotelRoom::select(DB::raw('SUM(quantity) AS totRoom'))->where(['hotel_id' => $key, 'status' => 'publish'])->first();
                    if (!empty($HotelRoom->totRoom)) {
                        $MisData['hotels'][$value] = $HotelRoom->totRoom;
                    } else {
                        $MisData['hotels'][$value] = 0;
                    }

                    $MasterInventory = MasterInventory::select('date', DB::raw('SUM(total_booked) as totalBook'))
                        ->where('hotel_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->groupBy('date')
                        ->pluck('totalBook', 'date');
                    foreach ($MasterInventory as $dates => $qty) {
                        if (empty($MisData['data'][$dates])) {
                            foreach ($hotelIds as $hids) {
                                $MisData['data'][$dates][$hids] = 0;
                            }
                        }
                        $MisData['data'][$dates][$key] = $qty;
                    }
                    ksort($MisData['data']);
                    if (!isset($MisData['data'])) {
                        $MisData['data'] = [];
                    }
                    $TotalInventory = MasterInventory::select(DB::raw('SUM(total_booked) as totalBook'), DB::raw('SUM(initial_quantity) as totalAvailable'))
                        ->where('hotel_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->first();
                    if (!empty($TotalInventory)) {
                        $MisData['totBooked'][$key] = !is_null($TotalInventory->totalBook) ? $TotalInventory->totalBook : 0;
                        $MisData['totAvailable'][$key] = !is_null($TotalInventory->totalAvailable) ? $TotalInventory->totalAvailable : 0;
                        $MisData['occupancy'][$key] = ($TotalInventory->totalBook != 0 && $TotalInventory->totalAvailable != 0) ? round(($TotalInventory->totalBook / $TotalInventory->totalAvailable) * 100, 2) : 0;
                    } else {
                        $MisData['totBooked'][$key] = 0;
                        $MisData['totAvailable'][$key] = 0;
                        $MisData['occupancy'][$key] = 0;
                    }
                    $AllAvailable += $MisData['totAvailable'][$key];
                    $AllBooked += $MisData['totBooked'][$key];

                }
                $GrandOccPercent = ($AllAvailable != 0 && $AllBooked != 0) ? round(($AllBooked / $AllAvailable) * 100, 2) : 0;
                $MisData['grandBooked'] = $AllBooked;
                $MisData['grandOcc'] = $GrandOccPercent;

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = count($MisData['hotels']) + 2;

                $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'Booking status of properties from ('. $start_date .' - '. $end_date .')');
                $sheet->mergeCells('A2:A3');
                $sheet->setCellValueByColumnAndRow(1,2,'Available');
                $j = 1;
                $total = 0;
                foreach($MisData['hotels'] as $keys => $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,2,$keys);
                    $sheet->setCellValueByColumnAndRow($j,3,$x_value);
                    $total += $x_value;
                }
                $sheet->setCellValueByColumnAndRow($total_column,2,'Total');
                $sheet->setCellValueByColumnAndRow($total_column,3,$total);
                $i = 4;
                foreach($MisData['data'] as $dt_key => $sheets_data){
                    // if (array_sum(array_values($sheets_data)) > 0) {
                        $j = 1;
                        $total = 0;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                            $total += $value;
                        }
                        $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                        $i++;
                    // }
                }
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $j = 1;
                foreach($MisData['totBooked'] as $keys => $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,$i,$MisData['grandBooked']);
                $i++;
                $sheet->setCellValueByColumnAndRow(1,$i,'Occupancy%');
                $j = 1;
                foreach($MisData['occupancy'] as $keys => $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,$i,$MisData['grandOcc']);

                $file_name = 'documents/Daywise_hotel_book_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'export_hotel_room_night_report') {
            if (!(parent::checkWritePrivilege(94))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $vender_id = 0;
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();

                $start_date = date("Y-m-d", strtotime($request->startDate));
                $end_date = date("Y-m-d", strtotime($request->endDate));

                $MisData = array();
                $difference = strtotime($end_date) - strtotime($start_date);
                $days = ($start_date == $end_date) ? 1 : round($difference / (60 * 60 * 24));

                $MisData = array();
                foreach ($MasterHotel as $key => $value) {
                    for($i = 0; $i <= $days; $i++) {
                        $checkDate = date("Y-m-d", strtotime($start_date .' + '. $i .' days'));
                        $OrderMaster = OrderMaster::select(DB::raw("SUM(DATEDIFF(end_date, start_date) * total_rooms)as totBook"))
                                    ->where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                                    ->where('created_at', 'like', $checkDate .'%')
                                    // ->groupBy(DB::raw("DATE_FORMAT(created_at, '%Y-%M-%d')"))
                                    ->first();
                        $MisData['data'][$checkDate][$key] = 0;
                        if (!empty($OrderMaster)) {
                            $MisData['data'][$checkDate][$key] = $OrderMaster->totBook;
                        }
                        $MmtOrderMaster = DB::table("mmt_order_masters")->select(DB::raw("SUM(NumberOfNights * total_rooms)as totBook"))
                                    ->where(['service_name_id' => $key, 'status' => 'confirmed'])
                                    ->where('booking_date', 'like', $checkDate .'%')
                                    ->first();

                        if (!empty($MmtOrderMaster)) {
                            $MisData['data'][$checkDate][$key] += $MmtOrderMaster->totBook;
                        }
                    }
                    $totalBook = 0;
                    $totalOrderMaster = OrderMaster::select(DB::raw("SUM(DATEDIFF(end_date, start_date) * total_rooms)as totBook"))
                                ->where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                                ->whereBetween('created_at', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                                ->first();
                    if (!empty($totalOrderMaster->totBook)) {
                        $totalBook = $totalOrderMaster->totBook;
                    }

                    $totalMmtOrder = DB::table("mmt_order_masters")->select(DB::raw("SUM(NumberOfNights * total_rooms)as totBook"))
                                ->where(['service_name_id' => $key, 'status' => 'confirmed'])
                                ->whereBetween('booking_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                                ->first();
                    if (!empty($totalMmtOrder->totBook)) {
                        $totalBook += $totalMmtOrder->totBook;
                    }
                    $MisData['total'][$key] = $totalBook;
                    $MisData['hotels'][] = $value;
                }
                $MisData['grandTotal'] = array_sum(array_values($MisData['total']));

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = count($MisData['hotels']) + 2;
                $headText = ($vender_id == 3) ? 'Eco Retreats' : 'Hotels';

                $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'No. of Daywise Booking Staus of '. $headText .' as on ('. Date("d-m-Y") .')');
                $sheet->setCellValueByColumnAndRow(1,2,'Date');
                $j = 1;
                $total = 0;
                foreach($MisData['hotels'] as $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,2,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,2,'Total');

                $i = 3;
                foreach($MisData['data'] as $dt_key => $sheets_data){
                    if (array_sum(array_values($sheets_data)) > 0) {
                        $j = 1;
                        $total = 0;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                            $total += $value;
                        }
                        $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                        $i++;
                    }
                }
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $j = 1;
                foreach($MisData['total'] as $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,$i,$MisData['grandTotal']);

                $file_name = 'documents/Daywise_room_nights_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'export_cancel_room_night_report') {
            if (!(parent::checkWritePrivilege(94))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $vender_id = 0;
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();

                $start_date = date("Y-m-d", strtotime($request->startDate));
                $end_date = date("Y-m-d", strtotime($request->endDate));

                $MisData = array();
                $difference = strtotime($end_date) - strtotime($start_date);
                $days = ($start_date == $end_date) ? 1 : round($difference / (60 * 60 * 24));

                $MisData = array();
                foreach ($MasterHotel as $key => $value) {
                    for($i = 0; $i <= $days; $i++) {
                        $checkDate = date("Y-m-d", strtotime($start_date .' + '. $i .' days'));
                        $OrderMaster = OrderMaster::select(DB::raw("SUM(DATEDIFF(end_date, start_date) * total_rooms)as totBook"))
                                    ->where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'cancelled', 'payment_status' => 'success'])
                                    ->where('cancel_date', 'like', $checkDate .'%')
                                    // ->groupBy(DB::raw("DATE_FORMAT(created_at, '%Y-%M-%d')"))
                                    ->first();
                        $MisData['data'][$checkDate][$key] = 0;
                        if (!empty($OrderMaster)) {
                            $MisData['data'][$checkDate][$key] = $OrderMaster->totBook;
                        }
                        $MmtOrderMaster = DB::table("mmt_order_masters")->select(DB::raw("SUM(NumberOfNights * total_rooms)as totBook"))
                                    ->where(['service_name_id' => $key, 'status' => 'cancelled'])
                                    ->where('cancel_date', 'like', $checkDate .'%')
                                    ->first();

                        if (!empty($MmtOrderMaster)) {
                            $MisData['data'][$checkDate][$key] += $MmtOrderMaster->totBook;
                        }
                    }
                    $totalBook = 0;
                    $totalOrderMaster = OrderMaster::select(DB::raw("SUM(DATEDIFF(end_date, start_date) * total_rooms)as totBook"))
                                ->where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'cancelled', 'payment_status' => 'success'])
                                ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                                ->first();
                    if (!empty($totalOrderMaster->totBook)) {
                        $totalBook = $totalOrderMaster->totBook;
                    }

                    $totalMmtOrder = DB::table("mmt_order_masters")->select(DB::raw("SUM(NumberOfNights * total_rooms)as totBook"))
                                ->where(['service_name_id' => $key, 'status' => 'cancelled'])
                                ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                                ->first();
                    if (!empty($totalMmtOrder->totBook)) {
                        $totalBook += $totalMmtOrder->totBook;
                    }
                    $MisData['total'][$key] = $totalBook;
                    $MisData['hotels'][] = $value;
                }
                $MisData['grandTotal'] = array_sum(array_values($MisData['total']));

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = count($MisData['hotels']) + 2;
                $headText = ($vender_id == 3) ? 'Eco Retreats' : 'Hotels';

                $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'No. of Daywise Cancelled Staus of '. $headText .' as on ('. Date("d-m-Y") .')');
                $sheet->setCellValueByColumnAndRow(1,2,'Date');
                $j = 1;
                $total = 0;
                foreach($MisData['hotels'] as $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,2,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,2,'Total');

                $i = 3;
                foreach($MisData['data'] as $dt_key => $sheets_data){
                    if (array_sum(array_values($sheets_data)) > 0) {
                        $j = 1;
                        $total = 0;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                            $total += $value;
                        }
                        $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                        $i++;
                    }
                }
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $j = 1;
                foreach($MisData['total'] as $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,$i,$MisData['grandTotal']);

                $file_name = 'documents/Daywise_cancelled_room_nights_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'export_hotel_pax_report') {
            if (!(parent::checkWritePrivilege(95))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $vender_id = 0;
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();

                $start_date = date("Y-m-d", strtotime($request->startDate));
                $end_date = date("Y-m-d", strtotime($request->endDate));
                $difference = strtotime($end_date) - strtotime($start_date);
                $days = ($start_date == $end_date) ? 1 : round($difference / (60 * 60 * 24));

                $MisData = array();
                // foreach ($MasterHotel as $key => $value) {
                //     $totalTent = $totalPax = 0;$PaxData = array();
                //     for($i = 0; $i <= $days; $i++) {
                //         $pax = $tents = 0;
                //         $checkDate = date("Y-m-d", strtotime($start_date .' + '. $i .' days'));

                //         $OrderMaster = OrderMaster::where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                //                     ->where('start_date', '<=', $checkDate)
                //                     ->where('end_date', '>', $checkDate)
                //                     ->get();
                //         if (!empty($OrderMaster)) {
                //             foreach ($OrderMaster as $val) {
                //                 $tents += $val->total_rooms;
                //                 $room_request = json_decode($val->room_request, 1);
                //                 foreach ($room_request as $roomno) {
                //                     $HotelRoom = HotelRoom::find($roomno['id']);
                //                     if ($roomno['child'] > 0) {
                //                         if ($roomno['child'] < $HotelRoom->children) {
                //                             $pax += $roomno['adult'];
                //                         } else {
                //                             $pax += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                //                         }
                //                     } else {
                //                         $pax += $roomno['adult'];
                //                     }
                //                 }
                //             }
                //         }
                //         $MmtOrderMaster = DB::table("mmt_order_masters")->where(['service_name_id' => $key, 'status' => 'confirmed'])
                //                         ->where('start_date', '<=', $checkDate)
                //                         ->where('end_date', '>', $checkDate)
                //                         ->get();
                //         if (!empty($MmtOrderMaster)) {
                //             foreach ($MmtOrderMaster as $val) {
                //                 $tents += $val->total_rooms;
                //                 $HotelRoom = HotelRoom::where('mmt_room_id', $val->RoomTypeCode)->first();
                //                 $room_response = json_decode($val->response, 1);
                //                 $room_request = $room_response['Booking']['RoomStay']['Room'];
                //                 if ($val->total_rooms > 1) {
                //                     foreach ($room_request as $roomno) {
                //                         if ($roomno['Child'] > 0) {
                //                             $add_child = 0;
                //                             if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                //                                 $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                //                                 if (!empty($filter_res)) { $add_child = count($filter_res); }
                //                             } elseif (isset($roomno['Age'])) {
                //                                 $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                //                             }
                //                             if ($roomno['Child'] < $HotelRoom->children) {
                //                                 $pax += $roomno['Adult'] + $add_child;
                //                             } else {
                //                                 $pax += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                //                             }
                //                         } else {
                //                             $pax += $roomno['Adult'];
                //                         }
                //                     }
                //                 } else {
                //                     if ($val->total_child > 0) {
                //                         $add_child = 0;
                //                         if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                //                             $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                //                             if (!empty($filter_res)) { $add_child = count($filter_res); }
                //                         } elseif (isset($room_request['Age'])) {
                //                             $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                //                         }
                //                         $pax += ($val->total_adults + $val->total_child + $add_child) - $HotelRoom->children;
                //                     } else {
                //                         $pax += $val->total_adults;
                //                     }
                //                 }
                //             }
                //         }
                //         $MisData['data'][$checkDate][$key] = array('tents' => $tents, 'pax' => $pax);
                //         $totalTent += $tents;
                //         $totalPax += $pax;
                //     }
                //     $MisData['total'][$key] = array('totalTents' => $totalTent, 'totalPax' => $totalPax);
                //     $MisData['hotels'][] = $value;
                // }
                $totalData = array_map(function ($val) {
                    return ['totalTents' => 0, 'totalPax' => 0];
                }, $MasterHotel);
                $totalTent = $totalPax = 0;$PaxData = array();
                for($i = 0; $i <= $days; $i++) {
                    $pax = $tents = 0;
                    $checkDate = date("Y-m-d", strtotime($start_date .' + '. $i .' days'));
                    $mData = array_map(function ($val) {
                        return ['tents' => 0, 'pax' => 0];
                    }, $MasterHotel);

                    $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                                ->whereIn('service_name_id', array_keys($MasterHotel))
                                ->where('start_date', '<=', $checkDate)
                                ->where('end_date', '>', $checkDate)
                                ->orderBy('service_name_id')
                                ->get();
                    if (!empty($OrderMaster)) {
                        foreach ($OrderMaster as $val) {
                            $room_request = json_decode($val->room_request, 1);
                            $pax = $tents = 0;
                            foreach ($room_request as $roomno) {
                                $HotelRoom = HotelRoom::find($roomno['id']);
                                if ($roomno['child'] > 0) {
                                    if ($roomno['child'] < $HotelRoom->children) {
                                        $pax += $roomno['adult'];
                                    } else {
                                        $pax += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                    }
                                } else {
                                    $pax += $roomno['adult'];
                                }
                            }
                            $mData[$val->service_name_id]['tents'] += $val->total_rooms;
                            $mData[$val->service_name_id]['pax'] += $pax;
                            $totalData[$val->service_name_id]['totalTents'] += $val->total_rooms;
                            $totalData[$val->service_name_id]['totalPax'] += $pax;
                        }
                    }
                    $MmtOrderMaster = DB::table("mmt_order_masters")->where(['status' => 'confirmed'])
                                    ->whereIn('service_name_id', array_keys($MasterHotel))
                                    ->where('start_date', '<=', $checkDate)
                                    ->where('end_date', '>', $checkDate)
                                    ->orderBy('service_name_id')
                                    ->get();
                    if (!empty($MmtOrderMaster)) {
                        foreach ($MmtOrderMaster as $val) {
                            $pax = $tents = 0;
                            $HotelRoom = HotelRoom::where('mmt_room_id', $val->RoomTypeCode)->first();
                            $room_response = json_decode($val->response, 1);
                            $room_request = $room_response['Booking']['RoomStay']['Room'];
                            if ($val->total_rooms > 1) {
                                foreach ($room_request as $roomno) {
                                    $add_child = 0;
                                    if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                        $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($roomno['Age'])) {
                                        $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                    }
                                    if ($roomno['Child'] > 0) {
                                        if ($roomno['Child'] < $HotelRoom->children) {
                                            $pax += $roomno['Adult'] + $add_child;
                                        } else {
                                            $pax += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                        }
                                    } else {
                                        $pax += $roomno['Adult'];
                                    }
                                }
                            } else {
                                if ($val->total_child > 0) {
                                    $add_child = 0;
                                    if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                        $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($room_request['Age'])) {
                                        $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                    }
                                    $pax += ($val->total_adults + $val->total_child + $add_child) - $HotelRoom->children;
                                } else {
                                    $pax += $val->total_adults;
                                }
                            }
                            $mData[$val->service_name_id]['tents'] += $val->total_rooms;
                            $mData[$val->service_name_id]['pax'] += $pax;
                            $totalData[$val->service_name_id]['totalTents'] += $val->total_rooms;
                            $totalData[$val->service_name_id]['totalPax'] += $pax;
                        }
                    }
                    $MisData['data'][$checkDate] = $mData;
                }
                $MisData['total'] = $totalData;
                $MisData['hotels'] = array_values($MasterHotel);

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = count($MisData['hotels']) + 1;
                $headText = ($vender_id == 3) ? 'Eco Retreats' : 'Hotels';

                $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'Statement of no. of Pax at different '. $headText .' for ('. date("d-m-Y", strtotime($start_date)) .' - '. date("d-m-Y", strtotime($end_date)) .')');
                $sheet->mergeCells('A2:A3');
                $sheet->setCellValueByColumnAndRow(1,2,'Date');
                $j = 2;
                $total = 0;
                foreach($MisData['hotels'] as $x_value) {
                    $sheet->mergeCellsByColumnAndRow($j, 2, ++$j, 2);
                    $sheet->setCellValueByColumnAndRow($j-1,2,$x_value);
                    $sheet->setCellValueByColumnAndRow($j-1,3,'No. of Tents');
                    $sheet->setCellValueByColumnAndRow($j,3,'No. of Pax');
                    $j++;
                }

                $i = 4;
                foreach($MisData['data'] as $dt_key => $sheets_data){
                        $j = 1;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value['tents']);
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value['pax']);
                        }
                        $i++;
                }
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $j = 1;
                foreach($MisData['total'] as $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value['totalTents']);
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value['totalPax']);
                }
                $file_name = 'documents/Hotel_pax_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'export_hotel_room_mis_report') {
            $HotelId = $request->hotelId;
            $hotelRooms = HotelRoom::where(['hotel_id' => $HotelId, 'status' => 'publish'])->pluck('title', 'id');

            $headerArr = array('Date');
            $headerArr = array_merge($headerArr, $hotelRooms->toArray());

            $csv = "documents/hotel_mis_report" . time() . ".csv";
            $csvname = public_path($csv);
            $fp = fopen($csvname, 'w');
            fputcsv($fp, $headerArr);

            $MisData = array();
            foreach ($hotelRooms as $key => $value) {
                $MasterInventory = MasterInventory::select('date', DB::raw('SUM(total_booked) as totalBook'))
                    ->where('room_id', $key)
                    ->where('date', '>=', date("Y-m-d"))
                    ->groupBy('date')
                    ->pluck('totalBook', 'date');
                foreach ($MasterInventory as $dates => $qty) {
                    $MisData[$dates][$key] = $qty;
                }
            }
            if (!empty($MisData)) {
                foreach ($MisData as $key => $value) {
                    $data['date'] = $key;
                    foreach ($MisData[$key] as $rid => $qty) {
                        $data[$rid] = $qty;
                    }
                    fputcsv($fp, $data);
                }
            }
            fclose($fp);
            return response()->download($csvname)->deleteFileAfterSend(true);
        } elseif ($request->request_type == 'export_block_data_csv') {
            $BlockData = DB::select($request->exportQuery);
            $csv = "documents/hotel_block_report" . time() . ".csv";
            $csvname = public_path($csv);

            $headerArr = array('Hotel Name', 'Room Type', 'Quantity', 'Date', 'Reason');

            $fp = fopen($csvname, 'w');
            fputcsv($fp, $headerArr);
            if (!empty($BlockData)) {
                foreach ($BlockData as $value) {

                    $data['hotel_name'] = $value->hotel_name;
                    $data['room_name'] = $value->room_name;
                    $data['quantity'] = $value->quantity;

                    $data['block_date'] = $value->block_date;
                    $data['block_reason'] = $value->block_reason;

                    fputcsv($fp, $data);
                }
            }
            fclose($fp);
            return response()->download($csvname)->deleteFileAfterSend(true);
        } elseif ($request->request_type == 'get_hotel_city') {
            $CityDetail = MasterHotel::select(DB::raw('DISTINCT(place) AS city'))->get()->pluck('city');
            if (!empty($CityDetail)) {
                $city = array();
                foreach ($CityDetail as $value) {
                    $city[$value] = $value;
                }
                $responce['status'] = 1;
                $responce['data'] = $city;
            } else {
                $responce['status'] = 0;
                $responce['data'] = array();
            }
        } elseif ($request->request_type == 'delete_blocked_hotels') {
            if (!(parent::checkWritePrivilege(12))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray, 1);
                $BlockedHotels = DB::table('blocked_hotels')->whereIn('id', $item_array)->get();
                foreach ($BlockedHotels as $BlockedData) {
                    $rooms = explode(',', $BlockedData->rooms);
                    $MasterHotel = MasterHotel::find($BlockedData->hotel_id);
                    $MasterInventory = MasterInventory::where('date', date("Y-m-d", strtotime($BlockedData->block_date)))->whereIn('room_id', $rooms)->get();
                    if (!empty($MasterInventory)) {
                        foreach($MasterInventory as $inventory) {
                            $HotelRoom = HotelRoom::find($inventory->room_id);
                            if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $inventory->date)
                                            ->where('rooms', $HotelRoom->id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                            ->get()->toArray();
                                $closed = 'false';
                                if (!empty($BlockedMmt)) {
                                    $closed = 'true';
                                }
                                $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                            <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                <AvailRateUpdate locatorID="1">
                                                    <DateRange from="'. $inventory->date . '" to="' . $inventory->date .'"/>
                                                    <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $inventory->total_available .'" closed="'. $closed .'" />
                                                </AvailRateUpdate>
                                            </AvailRateUpdateRQ>';
                                DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $inventory->total_available ."', '". $inventory->date ."')");

                                DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $inventory->total_available ."', '". $inventory->date ."')");
                            }
                            if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                                $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                                if (!empty($InvRateplanData)) {
                                    // Availability
                                    $closed = "Open";
                                    $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                ->where('block_date', $inventory->date)
                                                ->where('rooms', $HotelRoom->id)
                                                ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                                ->get()->toArray();
                                    if (!empty($BlockedMmt)) {
                                        $closed = "Close";
                                    }
                                    $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                    <AvailStatusMessage BookingLimit="'. $inventory->total_available .'">
                                                        <StatusApplicationControl Start="'. $inventory->date .'" End="'. $inventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                        <RestrictionStatus Status="'. $closed .'" />
                                                    </AvailStatusMessage>
                                                </AvailStatusMessages>
                                            </OTA_HotelAvailNotifRQ>';
                                    DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('delete_full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $inventory->total_available ."', '". $inventory->date ."')");
                                }
                            }
                        }
                    }
                }
                DB::table('blocked_hotels')->whereIn('id', $item_array)->delete();
                $responce['status'] = 1;
                $responce['message'] = 'Block data deleted successfully.';
            }
        } elseif ($request->request_type == 'get_initial_room_quantity') {
            $rooms = $request->roomIds;
            $HotelRoom = HotelRoom::select('id', 'title', 'quantity')->whereIn('id', $rooms)->where('status', 'publish')->get()->toArray();
            if (!empty($HotelRoom)) {
                $responce['status'] = 1;
                $responce['data'] = $HotelRoom;
            } else {
                $responce['status'] = 0;
                $responce['data'] = [];
            }
        } elseif ($request->request_type == 'print_booking_report') {
            if (!(parent::checkWritePrivilege(86))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $hotelId = $request->hotel_id;
                if ($hotelId != 0) {
                    $MasterHotelQuery->where('id', $hotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();
                $check_date = date("Y-m-d", strtotime($request->filter_date));
                $html = '';

                if ($request->report_type == 'book_date') {
                    $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">
                    <table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px;">
                    <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;" colspan="13"><h2>(Booking Date - '. date("d-M-Y", strtotime($check_date)) .')</h2></th></tr>
                    <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Sl no</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking ID</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Invoice Slno</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking Date</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Guest</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Unit</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Room Details</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Check In</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Check Out</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Nights</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Total Amount</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking Source</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking Status</strong></th></tr>';

                    $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                                    ->whereIn('service_name_id', $MasterHotel)
                                    ->where('created_at', 'LIKE', $check_date .'%')
                                    ->where('status', '!=', 'partially-cancelled')
                                    ->orderBy('created_at', 'DESC')
                                    ->get();
                    $count = 0;
                    if (!empty($OrderMaster->toArray())) {
                        foreach ($OrderMaster as $value) {
                            $room_details = json_decode($value->room_details, 1);
                            $rooms = '';
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled<br>('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A';
                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. ++$count .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->invoice_id .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $inv_slno .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y h:i a", strtotime($value->created_at)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->customer_name .'<br>'. $value->customer_phone .'<br>'. $value->customer_email . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->service_name . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $rooms . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($value->start_date)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($value->end_date)) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $night .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->total_order_price .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->order_type .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $status .'</td>
                            </tr>';
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->where('booking_date', 'LIKE', $check_date .'%')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            $rooms = '';
                            if ($value->booking_vendor_name == 'ClearTrip') {
                                $room_details = json_decode($value->room_details, 1);
                                foreach ($room_details as $room) {
                                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                }
                                $rooms = rtrim($rooms, ',');
                            } else {
                                $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            }
                            // $room_details = json_decode($value->room_details, 1);
                            // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                            // $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            // $rooms = '';
                            // foreach ($room_details as $room) {
                            //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            // }
                            // $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled<br>('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_id) ? $value->invoice_id : 'N/A';

                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. ++$count .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->order_id .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $inv_slno .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y h:i a", strtotime($value->booking_date)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->customer_name .'<br>'. $value->customer_phone .'<br>'. $value->customer_email . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->service_name . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $rooms . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($value->start_date)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($value->end_date)) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $night .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->total_order_price .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->booking_vendor_name .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $status .'</td>
                            </tr>';
                        }
                    }
                    $html .= '</table></div></body></html>';
                } elseif ($request->report_type == 'stay_date') {
                    $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">';

                    // $Orders = OrderMaster::where(['status' => 'completed'])
                    //             ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
                    //             ->whereIn('service_name_id', $MasterHotel)
                    //             ->where('start_date', '<=', $check_date)
                    //             ->where('end_date', '>', $check_date)
                    //             ->get();
                    $Orders = DB::table("order_masters AS OM")
                            ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                            ->where(['OM.status' => 'completed'])
                            ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                            ->whereIn('OD.service_name_id', $MasterHotel)
                            ->where('OD.start_date', '<=', $check_date)
                            ->where('OD.end_date', '>', $check_date)
                            ->select('OM.*')
                            ->groupBy('OM.id')
                            ->get();
                    if (!empty($Orders->toArray())) {
                        $MisHotelData = array();
                        foreach ($Orders as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            if ($value->service_type == 'hotel') {
                                $room_request = json_decode($value->room_request, 1);
                                foreach ($room_request as $roomno) {
                                    $HotelRoom = HotelRoom::find($roomno['id']);
                                    if ($roomno['child'] > 0) {
                                        if ($roomno['child'] < $HotelRoom->children) {
                                            $total_occ += $roomno['adult'];
                                        } else {
                                            $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['adult'];
                                    }
                                }
                                $room_details = json_decode($value->room_details, 1);
                                $rooms = '';
                                foreach ($room_details as $room) {
                                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                }
                                $rooms = rtrim($rooms, ',');
                                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                                $days = round($difference / (60 * 60 * 24));
                                $night = ($days == 0) ? 1 : $days;
                                $start_date = date("d-M-Y", strtotime($value->start_date));
                                $end_date = date("d-M-Y", strtotime($value->end_date));
                                $hotelId = $value->service_name_id;
                                $hotelName = $value->service_name;
                            }  else {
                                $OrderDetail = OrderDetail::select('service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                                if (empty($OrderDetail)) {
                                    continue;
                                }
                                $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                                $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                                $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                                $night = 1;
                                $hotelId = $OrderDetail->service_name_id;
                                $hotelName = $OrderDetail->service_name;
                                $value->total_rooms = $OrderDetail->totBooked;
                                $total_occ = $value->total_guests;
                            }

                            $MisHotelData[$hotelId]['data'][] = array(
                                'invoice_id' => $value->invoice_id,
                                'inv_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                                'book_date' => date("d-M-Y", strtotime($value->created_at)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => $value->senior_citizen,
                                'pickup' => $value->need_pickup,
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'sub_total' => $value->sub_total_price,
                                'gst' => $value->tax_amount,
                                'total_amount' => $value->total_order_price,
                                'order_type' => $value->order_type,
                                'service_type' => $value->service_type
                            );

                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                        }
                        foreach ($MisHotelData as $key => $val) {
                            $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                            ->where(['status' => 'completed', 'service_name_id' => $key])
                                            ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                            ->where('start_date', '<=', $check_date)
                                            ->where('end_date', '>', $check_date)
                                            ->groupBy('service_item_id')
                                            ->pluck('totBooked', 'service_item_name')->toArray();
                            $MisHotelData[$key]['rooms'] = $OrderDetail;
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                            ->whereIn('service_name_id', $MasterHotel)
                            ->where('start_date', '<=', $check_date)
                            ->where('end_date', '>', $check_date)
                            ->where('status', 'confirmed')
                            ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            $total_occ = 0;
                            $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                            $room_response = json_decode($value->response, 1);
                            $room_request = $room_response['Booking']['RoomStay']['Room'];
                            if ($value->total_rooms > 1) {
                                foreach ($room_request as $roomno) {
                                    if ($roomno['Child'] > 0) {
                                        $add_child = 0;
                                        if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                            $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                            if (!empty($filter_res)) { $add_child = count($filter_res); }
                                        } elseif (isset($roomno['Age'])) {
                                            $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                        }
                                        if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                            $total_occ += $roomno['Adult'] + $add_child;
                                        } else {
                                            $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['Adult'];
                                    }
                                }
                            } else {
                                if ($value->total_child > 0) {
                                    $add_child = 0;
                                    if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                        $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($room_request['Age'])) {
                                        $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                    }
                                    $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                                } else {
                                    $total_occ = $value->total_adults;
                                }
                            }

                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;

                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                            $MisHotelData[$value->service_name_id]['data'][] = array(
                                'invoice_id' => $value->order_id,
                                'inv_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                                'oderID' => $value->id,
                                'book_date' => date("d-M-Y", strtotime($value->booking_date)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'sub_total' => $value->sub_total_price,
                                'gst' => $value->tax_amount,
                                'total_amount' => $value->total_order_price,
                                'order_type' => $value->booking_vendor_name,
                                'service_type' => ''
                            );
                            $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                            $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                            $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                        }
                    }
                    foreach ($MisHotelData as $key => $val) {
                        // $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                        //                 ->where(['service_type' => 'hotel', 'status' => 'completed', 'service_name_id' => $key])
                        //                 ->where('start_date', '<=', $check_date)
                        //                 ->where('end_date', '>', $check_date)
                        //                 ->groupBy('service_item_id')
                        //                 ->pluck('totBooked', 'service_item_name')->toArray();
                        // $MisHotelData[$key]['rooms'] = $OrderDetail;

                        $html .= '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px; margin-bottom: 20px;">
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;" colspan="13"><h2>'. $val['name'] .' (Stay by Date - '. date("d-M-Y", strtotime($check_date)) .')</h2></th>
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Sl No</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Booking ID</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Invoive Slno</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Guest</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Room Details</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Check In</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Check Out</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Nights</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Occupancy</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Amount Before Tax</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>GST Amount</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Total Amount</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Booking Source</strong></th></tr>';
                        $count = 0;
                        foreach($val['data'] as $details) {
                            $src = ($details['sr_citizen'] == 1) ? '(Sr. Citizen) ' : '';
                            $pckup = ($details['pickup'] == 'Yes') ? '(Pickup Required)' : '';
                            $ser_type = ($details['service_type'] == 'tour') ? '<br>(Package)' : '';
                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. ++$count .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['invoice_id'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['inv_slno'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['guest_name'] .'<br>'. $details['guest_phone'] .'<br>'. $details['guest_email'] . '<br>'. $src . $pckup .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['rooms'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($details['check_in'])) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($details['check_out'])) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['nights'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['occupancy'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['sub_total'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['gst'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['total_amount'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['order_type'] . $ser_type .'</td></tr>';
                        }
                        $html .= '<tr style="font-size:14px;"><th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;" colspan="8">Total Bookings:'. $val['total_book']  .' | '. implode(' | ', array_map(function ($v, $k) { return $k.':'.$v; },$MisHotelData[$key]['rooms'],array_keys($MisHotelData[$key]['rooms']))) .' | Total Booked Rooms:'. $val['total_rooms'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $val['total_occupancy'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;" colspan="4"></th>
                        </tr></table>';

                    }
                    $html .= '</div></body></html>';
                }

                $file = 'documents/Booking_report_' . date("d-m-Y h-i-a") . '.pdf';
                $pdfname = public_path($file);
                PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                // echo $this->site . $file;
                // exit;
                $responce['status'] = 1;
                $responce['file_path'] = $file;
                // return response()->download($pdfname)->deleteFileAfterSend(true);
            }
        } elseif ($request->request_type == 'export_booking_report') {
            if (!(parent::checkWritePrivilege(86))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $hotelId = $request->hotel_id;
                if ($hotelId != 0) {
                    $MasterHotelQuery->where('id', $hotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();
                $check_date = date("Y-m-d", strtotime($request->filter_date));
                $html = '';

                if ($request->report_type == 'book_date') {

                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = 12;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'(Booking Date - '. date("d-M-Y", strtotime($check_date)) .')');

                    $sheet->setCellValueByColumnAndRow(1,2,'Booking ID');
                    $sheet->setCellValueByColumnAndRow(2,2,'Invoice Slno');
                    $sheet->setCellValueByColumnAndRow(3,2,'Booking Date');
                    $sheet->setCellValueByColumnAndRow(4,2,'Guest');
                    $sheet->setCellValueByColumnAndRow(5,2,'Unit');
                    $sheet->setCellValueByColumnAndRow(6,2,'Room Details');
                    $sheet->setCellValueByColumnAndRow(7,2,'Check In');
                    $sheet->setCellValueByColumnAndRow(8,2,'Check Out');
                    $sheet->setCellValueByColumnAndRow(9,2,'Nights');
                    $sheet->setCellValueByColumnAndRow(10,2,'Total Amount');
                    $sheet->setCellValueByColumnAndRow(11,2,'Booking Source');
                    $sheet->setCellValueByColumnAndRow(12,2,'Booking Status');

                    $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                                    ->whereIn('service_name_id', $MasterHotel)
                                    ->where('created_at', 'LIKE', $check_date .'%')
                                    ->where('status', '!=', 'partially-cancelled')
                                    ->orderBy('created_at', 'DESC')
                                    ->get();
                    if (!empty($OrderMaster->toArray())) {
                        $i = 3;
                        foreach ($OrderMaster as $value) {
                            $room_details = json_decode($value->room_details, 1);
                            $rooms = '';
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled , ('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A';

                            $sheet->setCellValueByColumnAndRow(1,$i,$value->invoice_id);
                            $sheet->setCellValueByColumnAndRow(2,$i,$inv_slno);
                            $sheet->setCellValueByColumnAndRow(3,$i,date("d-M-Y h:i a", strtotime($value->created_at)));
                            $sheet->setCellValueByColumnAndRow(4,$i,$value->customer_name .' , '. $value->customer_phone .' , '. $value->customer_email);
                            $sheet->setCellValueByColumnAndRow(5,$i,$value->service_name);
                            $sheet->setCellValueByColumnAndRow(6,$i,$rooms);
                            $sheet->setCellValueByColumnAndRow(7,$i,date("d-M-Y", strtotime($value->start_date)));
                            $sheet->setCellValueByColumnAndRow(8,$i,date("d-M-Y", strtotime($value->end_date)));
                            $sheet->setCellValueByColumnAndRow(9,$i,$night);
                            $sheet->setCellValueByColumnAndRow(10,$i,$value->total_order_price);
                            $sheet->setCellValueByColumnAndRow(11,$i,$value->order_type);
                            $sheet->setCellValueByColumnAndRow(12,$i,$status);
                            $i++;
                        }

                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->where('booking_date', 'LIKE', $check_date .'%')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            $rooms = '';
                            if ($value->booking_vendor_name == 'ClearTrip') {
                                $room_details = json_decode($value->room_details, 1);
                                foreach ($room_details as $room) {
                                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                }
                                $rooms = rtrim($rooms, ',');
                            } else {
                                $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            }
                            // $room_details = json_decode($value->room_details, 1);
                            // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                            // $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            // $rooms = '';
                            // foreach ($room_details as $room) {
                            //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            // }
                            // $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled , ('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_id) ? $value->invoice_id : 'N/A';

                            $sheet->setCellValueByColumnAndRow(1,$i,$value->order_id);
                            $sheet->setCellValueByColumnAndRow(2,$i,$inv_slno);
                            $sheet->setCellValueByColumnAndRow(3,$i,date("d-M-Y h:i a", strtotime($value->booking_date)));
                            $sheet->setCellValueByColumnAndRow(4,$i,$value->customer_name .' , '. $value->customer_phone .' , '. $value->customer_email);
                            $sheet->setCellValueByColumnAndRow(5,$i,$value->service_name);
                            $sheet->setCellValueByColumnAndRow(6,$i,$rooms);
                            $sheet->setCellValueByColumnAndRow(7,$i,date("d-M-Y", strtotime($value->start_date)));
                            $sheet->setCellValueByColumnAndRow(8,$i,date("d-M-Y", strtotime($value->end_date)));
                            $sheet->setCellValueByColumnAndRow(9,$i,$night);
                            $sheet->setCellValueByColumnAndRow(10,$i,$value->total_order_price);
                            $sheet->setCellValueByColumnAndRow(11,$i,$value->booking_vendor_name);
                            $sheet->setCellValueByColumnAndRow(12,$i,$status);
                            $i++;
                        }
                    }
                    $file_name = 'documents/Booking_report_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } elseif ($request->report_type == 'stay_date') {
                    // $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">';

                    // $Orders = OrderMaster::where(['status' => 'completed'])
                    //         ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
                    //         ->whereIn('service_name_id', $MasterHotel)
                    //         ->where('start_date', '<=', $check_date)
                    //         ->where('end_date', '>', $check_date)
                    //         ->get();

                    $Orders = DB::table("order_masters AS OM")
                            ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                            ->where(['OM.status' => 'completed'])
                            ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                            ->whereIn('OD.service_name_id', $MasterHotel)
                            ->where('OD.start_date', '<=', $check_date)
                            ->where('OD.end_date', '>', $check_date)
                            ->select('OM.*')
                            ->groupBy('OM.id')
                            ->get();
                    if (!empty($Orders->toArray())) {
                        $MisHotelData = array();
                        foreach ($Orders as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            if ($value->service_type == 'hotel') {
                                $room_request = json_decode($value->room_request, 1);
                                foreach ($room_request as $roomno) {
                                    $HotelRoom = HotelRoom::find($roomno['id']);
                                    if ($roomno['child'] > 0) {
                                        if ($roomno['child'] < $HotelRoom->children) {
                                            $total_occ += $roomno['adult'];
                                        } else {
                                            $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['adult'];
                                    }
                                }
                                $room_details = json_decode($value->room_details, 1);
                                $rooms = '';
                                foreach ($room_details as $room) {
                                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                }
                                $rooms = rtrim($rooms, ',');
                                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                                $days = round($difference / (60 * 60 * 24));
                                $night = ($days == 0) ? 1 : $days;
                                $start_date = date("d-M-Y", strtotime($value->start_date));
                                $end_date = date("d-M-Y", strtotime($value->end_date));
                                $hotelId = $value->service_name_id;
                                $hotelName = $value->service_name;
                            }  else {
                                $OrderDetail = OrderDetail::select('service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                                if (empty($OrderDetail)) {
                                    continue;
                                }
                                $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                                $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                                $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                                $night = 1;
                                $hotelId = $OrderDetail->service_name_id;
                                $hotelName = $OrderDetail->service_name;
                                $value->total_rooms = $OrderDetail->totBooked;
                                $total_occ = $value->total_guests;
                            }

                            $MisHotelData[$hotelId]['data'][] = array(
                                'invoice_id' => $value->invoice_id,
                                'inv_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                                'book_date' => date("d-M-Y", strtotime($value->created_at)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => $value->senior_citizen,
                                'pickup' => $value->need_pickup,
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'sub_total' => $value->sub_total_price,
                                'gst' => $value->tax_amount,
                                'total_amount' => $value->total_order_price,
                                'order_type' => $value->order_type,
                                'payment_method' => $value->payment_method,
                                'service_type' => $value->service_type
                            );

                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                        }
                        foreach ($MisHotelData as $key => $val) {
                            $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                            ->where(['status' => 'completed', 'service_name_id' => $key])
                                            ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                            ->where('start_date', '<=', $check_date)
                                            ->where('end_date', '>', $check_date)
                                            ->groupBy('service_item_id')
                                            ->pluck('totBooked', 'service_item_name')->toArray();
                            $MisHotelData[$key]['rooms'] = $OrderDetail;
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                            ->whereIn('service_name_id', $MasterHotel)
                            ->where('start_date', '<=', $check_date)
                            ->where('end_date', '>', $check_date)
                            ->where('status', 'confirmed')
                            ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            $total_occ = 0;
                            $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                            $room_response = json_decode($value->response, 1);
                            $room_request = $room_response['Booking']['RoomStay']['Room'];
                            if ($value->total_rooms > 1) {
                                foreach ($room_request as $roomno) {
                                    if ($roomno['Child'] > 0) {
                                        $add_child = 0;
                                        if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                            $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                            if (!empty($filter_res)) { $add_child = count($filter_res); }
                                        } elseif (isset($roomno['Age'])) {
                                            $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                        }
                                        if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                            $total_occ += $roomno['Adult'] + $add_child;
                                        } else {
                                            $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['Adult'];
                                    }
                                }
                            } else {
                                if ($value->total_child > 0) {
                                    $add_child = 0;
                                    if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                        $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($room_request['Age'])) {
                                        $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                    }
                                    $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                                } else {
                                    $total_occ = $value->total_adults;
                                }
                            }
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;

                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                            $MisHotelData[$value->service_name_id]['data'][] = array(
                                'invoice_id' => $value->order_id,
                                'inv_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                                'oderID' => $value->id,
                                'book_date' => date("d-M-Y", strtotime($value->booking_date)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'sub_total' => $value->sub_total_price,
                                'gst' => $value->tax_amount,
                                'total_amount' => $value->total_order_price,
                                'order_type' => $value->booking_vendor_name,
                                'payment_method' => 'N/A',
                                'service_type' => ''
                            );
                            $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                            $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                            $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                        }
                    }
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = 13;

                    $i = 1;
                    foreach ($MisHotelData as $key => $val) {

                        $sheet->mergeCellsByColumnAndRow(1, $i, $total_column, $i);
                        $sheet->setCellValueByColumnAndRow(1,$i,$val['name'] .' (Stay by Date - '. date("d-M-Y", strtotime($check_date)) .')');
                        $i++;

                        $sheet->setCellValueByColumnAndRow(1,$i,'Booking ID');
                        $sheet->setCellValueByColumnAndRow(2,$i,'Invoice Slno');
                        $sheet->setCellValueByColumnAndRow(3,$i,'Guest');
                        $sheet->setCellValueByColumnAndRow(4,$i,'Room Details');
                        $sheet->setCellValueByColumnAndRow(5,$i,'Check In');
                        $sheet->setCellValueByColumnAndRow(6,$i,'Check Out');
                        $sheet->setCellValueByColumnAndRow(7,$i,'Nights');
                        $sheet->setCellValueByColumnAndRow(8,$i,'Occupancy');
                        $sheet->setCellValueByColumnAndRow(9,$i,'Amount Before Tax');
                        $sheet->setCellValueByColumnAndRow(10,$i,'GST Amount');
                        $sheet->setCellValueByColumnAndRow(11,$i,'Total Amount');
                        $sheet->setCellValueByColumnAndRow(12,$i,'Booking Source');
                        $sheet->setCellValueByColumnAndRow(13,$i,'Payment Method');
                        $i++;

                        foreach($val['data'] as $details) {
                            $src = ($details['sr_citizen'] == 1) ? ', Sr. Citizen' : '';
                            $pckup = ($details['pickup'] == 'Yes') ? ', Pickup Required' : '';
                            $ser_type = ($details['service_type'] == 'tour') ? ', Package' : '';
                            $sheet->setCellValueByColumnAndRow(1,$i,$details['invoice_id']);
                            $sheet->setCellValueByColumnAndRow(2,$i,$details['inv_slno']);
                            $sheet->setCellValueByColumnAndRow(3,$i,$details['guest_name'] .' , '. $details['guest_phone'] .' , '. $details['guest_email'] . $src . $pckup);
                            $sheet->setCellValueByColumnAndRow(4,$i,$details['rooms']);
                            $sheet->setCellValueByColumnAndRow(5,$i,date("d-M-Y", strtotime($details['check_in'])));
                            $sheet->setCellValueByColumnAndRow(6,$i,date("d-M-Y", strtotime($details['check_out'])));
                            $sheet->setCellValueByColumnAndRow(7,$i,$details['nights']);
                            $sheet->setCellValueByColumnAndRow(8,$i,$details['occupancy']);
                            $sheet->setCellValueByColumnAndRow(9,$i,$details['sub_total']);
                            $sheet->setCellValueByColumnAndRow(10,$i,$details['gst']);
                            $sheet->setCellValueByColumnAndRow(11,$i,$details['total_amount']);
                            $sheet->setCellValueByColumnAndRow(12,$i,$details['order_type'] . $ser_type);
                            $sheet->setCellValueByColumnAndRow(13,$i,$details['payment_method']);
                            $i++;
                        }
                        $sheet->mergeCellsByColumnAndRow(1, $i, 7, $i);
                        $sheet->setCellValueByColumnAndRow(1,$i,'Total Bookings:'. $val['total_book']  .' | '. implode(' | ', array_map(function ($v, $k) { return $k.':'.$v; },$MisHotelData[$key]['rooms'],array_keys($MisHotelData[$key]['rooms']))) .' | Total Booked Rooms:'. $val['total_rooms']);
                        // $i++;
                        $sheet->setCellValueByColumnAndRow(8,$i,$val['total_occupancy']);
                        $i += 2;
                        // $html .= '<tr style="font-size:14px;"><th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;" colspan="6">Total Bookings:'. $val['total_book']  .' | '. implode(' | ', array_map(function ($v, $k) { return $k.':'.$v; },$MisHotelData[$key]['rooms'],array_keys($MisHotelData[$key]['rooms']))) .' | Total Booked Rooms:'. $val['total_rooms'] .'</th>
                        // <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $val['total_occupancy'] .'</th>
                        // <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;" colspan="4"></th>
                        // </tr></table>';

                    }
                    $file_name = 'documents/Stay_by_date_report_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                    // $html .= '</div></body></html>';
                }

                // $file = 'documents/Booking_report_' . date("d-m-Y h-i-a") . '.pdf';
                // $pdfname = public_path($file);
                // PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                // // echo $this->site . $file;
                // // exit;
                // $responce['status'] = 1;
                // $responce['file_path'] = $file;
                // // return response()->download($pdfname)->deleteFileAfterSend(true);
            }
        } elseif ($request->request_type == 'export_booking_custom_report') {
            if (!(parent::checkWritePrivilege(86))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $hotelId = $request->hotel_id;
                if ($hotelId != 0) {
                    $MasterHotelQuery->where('id', $hotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();
                $check_date = date("Y-m-d", strtotime($request->filter_date));
                $html = '';

                if ($request->report_type == 'book_date') {

                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = 10;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'(Booking Date - '. date("d-M-Y", strtotime($check_date)) .')');

                    $sheet->setCellValueByColumnAndRow(1,2,'Booking ID');
                    $sheet->setCellValueByColumnAndRow(2,2,'Invoice Slno');
                    $sheet->setCellValueByColumnAndRow(3,2,'Customer Name');
                    $sheet->setCellValueByColumnAndRow(4,2,'Check-in');
                    $sheet->setCellValueByColumnAndRow(5,2,'GST Details');
                    $sheet->setCellValueByColumnAndRow(6,2,'Unit');
                    $sheet->setCellValueByColumnAndRow(7,2,'Gross Value');
                    $sheet->setCellValueByColumnAndRow(8,2,'CGST');
                    $sheet->setCellValueByColumnAndRow(9,2,'SGST');
                    $sheet->setCellValueByColumnAndRow(10,2,'IGST');
                    $sheet->setCellValueByColumnAndRow(11,2,'Amount');

                    $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                                    ->whereIn('service_name_id', $MasterHotel)
                                    ->where('created_at', 'LIKE', $check_date .'%')
                                    ->where('status', '!=', 'partially-cancelled')
                                    ->orderBy('created_at', 'DESC')
                                    ->get();
                    $i = 3;$grandTotal = 0;
                    if (!empty($OrderMaster->toArray())) {
                        foreach ($OrderMaster as $value) {

                            $status = ($value->status == 'cancelled') ? 'Cancelled , ('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A';
                            $gst = round($value->tax_amount / 2);
                            $grandTotal += $value->total_order_price;
                            $subtotal = ($value->status == 'cancelled') ? $value->total_order_price : $value->sub_total_price;
                            $gst = ($value->status == 'cancelled') ? '' : $gst;

                            $sheet->setCellValueByColumnAndRow(1,$i,$value->invoice_id);
                            $sheet->setCellValueByColumnAndRow(2,$i,$inv_slno);
                            $sheet->setCellValueByColumnAndRow(3,$i,$value->customer_name);
                            $sheet->setCellValueByColumnAndRow(4,$i,date("d-M-Y", strtotime($value->start_date)));
                            $sheet->setCellValueByColumnAndRow(5,$i,$value->gst_regd_no);
                            $sheet->setCellValueByColumnAndRow(6,$i,$value->service_name);
                            $sheet->setCellValueByColumnAndRow(7,$i,$subtotal);
                            $sheet->setCellValueByColumnAndRow(8,$i,$gst);
                            $sheet->setCellValueByColumnAndRow(9,$i,$gst);
                            $sheet->setCellValueByColumnAndRow(10,$i,'');
                            $sheet->setCellValueByColumnAndRow(11,$i,$value->total_order_price);
                            $i++;
                        }
                    }
                    $sheet->mergeCellsByColumnAndRow(1, $i, 10, $i);
                    $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                    $sheet->setCellValueByColumnAndRow(11,$i,$grandTotal);

                    $file_name = 'documents/Custom_booking_report_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } elseif ($request->report_type == 'stay_date') {
                    $MisHotelData = array();
                    foreach ($MasterHotel as $HotelId) {
                        $HotelRooms = HotelRoom::where(['hotel_id' => $HotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->pluck('title', 'id')->toArray();
                        // $Orders = OrderMaster::where(['status' => 'completed'])
                        //         ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
                        //         ->where('service_name_id', $HotelId)
                        //         ->where('start_date', '<=', $check_date)
                        //         ->where('end_date', '>', $check_date)
                        //         ->get();

                        $Orders = DB::table("order_masters AS OM")
                                ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                                ->where(['OM.status' => 'completed'])
                                ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                                ->where('OD.service_name_id', $HotelId)
                                ->where('OD.start_date', '<=', $check_date)
                                ->where('OD.end_date', '>', $check_date)
                                ->select('OM.*')
                                ->groupBy('OM.id')
                                ->get();
                        if (!empty($Orders->toArray())) {
                            foreach ($Orders as $key => $value) {
                                $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                                $room_data = array_map(function ($val) {
                                    return 0;
                                }, $HotelRooms);
                                if ($value->service_type == 'hotel') {
                                    $room_request = json_decode($value->room_request, 1);
                                    foreach ($room_request as $roomno) {
                                        $HotelRoom = HotelRoom::find($roomno['id']);
                                        if ($roomno['child'] > 0) {
                                            if ($roomno['child'] < $HotelRoom->children) {
                                                $total_occ += $roomno['adult'];
                                            } else {
                                                $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                            }
                                        } else {
                                            $total_occ += $roomno['adult'];
                                        }
                                    }
                                    $room_details = json_decode($value->room_details, 1);
                                    $rooms = '';
                                    foreach ($room_details as $rid => $room) {
                                        $room_data[$rid] = $room['quantity'];
                                        // $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                    }
                                    // $rooms = rtrim($rooms, ',');
                                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                                    $days = round($difference / (60 * 60 * 24));
                                    $night = ($days == 0) ? 1 : $days;
                                    $start_date = date("d-M-Y", strtotime($value->start_date));
                                    $end_date = date("d-M-Y", strtotime($value->end_date));
                                    $hotelId = $value->service_name_id;
                                    $hotelName = $value->service_name;
                                }  else {
                                    $OrderDetail = OrderDetail::select('service_item_id', 'service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                                    if (empty($OrderDetail)) {
                                        continue;
                                    }
                                    $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                                    $room_data[$OrderDetail->service_item_id] = $OrderDetail->totBooked;
                                    $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                                    $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                                    $night = 1;
                                    $hotelId = $OrderDetail->service_name_id;
                                    $hotelName = $OrderDetail->service_name;
                                    $value->total_rooms = $OrderDetail->totBooked;
                                    $total_occ = $value->total_guests;
                                }

                                $MisHotelData[$hotelId]['data'][] = array(
                                    'invoice_id' => $value->invoice_id,
                                    'invoice_sl' => $value->invoice_serial,
                                    'book_date' => date("d-M-Y", strtotime($value->created_at)),
                                    'guest_name' => $value->customer_name,
                                    'guest_phone' => $value->customer_phone,
                                    'guest_email' => $value->customer_email,
                                    'sr_citizen' => $value->senior_citizen,
                                    'pickup' => $value->need_pickup,
                                    'unit_name' => $value->service_name,
                                    'rooms' => $room_data,
                                    'check_in' => $start_date,
                                    'check_out' => $end_date,
                                    'nights' => $night,
                                    'occupancy' => $total_occ,
                                    'sub_total' => $value->sub_total_price,
                                    'gst' => $value->tax_amount,
                                    'total_amount' => $value->total_order_price,
                                    'order_type' => $value->order_type,
                                    'payment_method' => $value->payment_method,
                                    'service_type' => $value->service_type
                                );

                                $MisHotelData[$hotelId]['name'] = $hotelName;
                                $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                                $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                                $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                                $MisHotelData[$hotelId]['room_cats'] = array_values($HotelRooms);
                            }
                            foreach ($MisHotelData as $key => $val) {
                                $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                                ->where(['status' => 'completed', 'service_name_id' => $key])
                                                ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                                ->where('start_date', '<=', $check_date)
                                                ->where('end_date', '>', $check_date)
                                                ->groupBy('service_item_id')
                                                ->pluck('totBooked', 'service_item_name')->toArray();
                                $MisHotelData[$key]['rooms'] = $OrderDetail;
                            }
                        }
                        $MmtOrders = DB::table('mmt_order_masters')
                                ->where('service_name_id', $HotelId)
                                ->where('start_date', '<=', $check_date)
                                ->where('end_date', '>', $check_date)
                                ->where('status', 'confirmed')
                                ->get();
                        if (!empty($MmtOrders->toArray())) {
                            foreach ($MmtOrders as $key => $value) {
                                $total_occ = 0;
                                $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                                $room_response = json_decode($value->response, 1);
                                $room_request = $room_response['Booking']['RoomStay']['Room'];
                                if ($value->total_rooms > 1) {
                                    foreach ($room_request as $roomno) {
                                        if ($roomno['Child'] > 0) {
                                            $add_child = 0;
                                            if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                                $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                                if (!empty($filter_res)) { $add_child = count($filter_res); }
                                            } elseif (isset($roomno['Age'])) {
                                                $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                            }
                                            if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                                $total_occ += $roomno['Adult'] + $add_child;
                                            } else {
                                                $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                            }
                                        } else {
                                            $total_occ += $roomno['Adult'];
                                        }
                                    }
                                } else {
                                    if ($value->total_child > 0) {
                                        $add_child = 0;
                                        if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                            $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                            if (!empty($filter_res)) { $add_child = count($filter_res); }
                                        } elseif (isset($room_request['Age'])) {
                                            $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                        }
                                        $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                                    } else {
                                        $total_occ = $value->total_adults;
                                    }
                                }
                                $room_data = array_map(function ($val) {
                                    return 0;
                                }, $HotelRooms);
                                $room = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                                $room_data[$room->id] = $value->total_rooms;
                                $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                                $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;
                                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                                $days = round($difference / (60 * 60 * 24));
                                $night = ($days == 0) ? 1 : $days;
                                $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                                $MisHotelData[$value->service_name_id]['data'][] = array(
                                    'invoice_id' => $value->order_id,
                                    'invoice_sl' => 'N/A',
                                    'oderID' => $value->id,
                                    'book_date' => date("d-M-Y", strtotime($value->booking_date)),
                                    'guest_name' => $value->customer_name,
                                    'guest_phone' => $value->customer_phone,
                                    'guest_email' => $value->customer_email,
                                    'sr_citizen' => 0,
                                    'pickup' => 'No',
                                    'unit_name' => $value->service_name,
                                    'rooms' => $room_data,
                                    'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                    'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                    'nights' => $night,
                                    'occupancy' => $total_occ,
                                    'sub_total' => $value->sub_total_price,
                                    'gst' => $value->tax_amount,
                                    'total_amount' => $value->total_order_price,
                                    'order_type' => $value->booking_vendor_name,
                                    'payment_method' => 'N/A',
                                    'service_type' => ''
                                );
                                $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                                $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                                $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                                $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                                $MisHotelData[$value->service_name_id]['room_cats'] = array_values($HotelRooms);
                            }
                        }
                    }
                    //  print_r($MisHotelData);exit;
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();

                    $i = 1;
                    foreach ($MisHotelData as $key => $val) {
                        $total_column = 9 + count($val['room_cats']);
                        $sheet->mergeCellsByColumnAndRow(1, $i, $total_column, $i);
                        $sheet->setCellValueByColumnAndRow(1,$i,'Guest Arrival Details Of '. $val['name'] .' '. date("d-M-Y", strtotime($check_date)));
                        $i++;

                        $sheet->setCellValueByColumnAndRow(1,$i,'Sl No.');
                        $sheet->setCellValueByColumnAndRow(2,$i,'Booking ID');
                        $sheet->setCellValueByColumnAndRow(3,$i,'Invoice Slno');
                        $sheet->setCellValueByColumnAndRow(4,$i,'Check In');
                        $sheet->setCellValueByColumnAndRow(5,$i,'Check Out');
                        $sheet->setCellValueByColumnAndRow(6,$i,'Customer Name');
                        $sheet->setCellValueByColumnAndRow(7,$i,'Customer Number');

                        $j = 7;
                        foreach($val['room_cats'] as $rname) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$rname);

                        }
                        $sheet->setCellValueByColumnAndRow(++$j,$i,'No Of People');
                        $sheet->setCellValueByColumnAndRow(++$j,$i,'Arrival Time');
                        $i++;
                        $sl = 1;
                        $roomTotal = array();
                        foreach($val['data'] as $details) {
                            $src = ($details['sr_citizen'] == 1) ? ', Sr. Citizen' : '';
                            $pckup = ($details['pickup'] == 'Yes') ? ', Pickup Required' : '';
                            $ser_type = ($details['service_type'] == 'tour') ? ', Package' : '';
                            $sheet->setCellValueByColumnAndRow(1,$i,$sl);
                            $sheet->setCellValueByColumnAndRow(2,$i,$details['invoice_id']);
                            $sheet->setCellValueByColumnAndRow(3,$i,$details['invoice_sl']);
                            $sheet->setCellValueByColumnAndRow(4,$i,date("d-M-Y", strtotime($details['check_in'])));
                            $sheet->setCellValueByColumnAndRow(5,$i,date("d-M-Y", strtotime($details['check_out'])));
                            $sheet->setCellValueByColumnAndRow(6,$i,$details['guest_name'] . $src . $pckup);
                            $sheet->setCellValueByColumnAndRow(7,$i,$details['guest_phone']);
                            $j = 7;
                            foreach($details['rooms'] as $rname => $qty) {
                                $sheet->setCellValueByColumnAndRow(++$j,$i,$qty);
                                $roomTotal[$j] = isset($roomTotal[$j]) ? $roomTotal[$j] + $qty : $qty;
                            }
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$details['occupancy']);
                            $sheet->setCellValueByColumnAndRow(++$j,$i,'');
                            $i++;$sl++;
                        }
                        $sheet->mergeCellsByColumnAndRow(1, $i, 5, $i);
                        $sheet->setCellValueByColumnAndRow(6,$i,'TOTAL');
                        // $sheet->setCellValueByColumnAndRow(7,$i,$val['total_occupancy']);
                        $j = 7;
                        foreach ($roomTotal as $key => $rtQty) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$rtQty);
                        }
                        $sheet->setCellValueByColumnAndRow(++$j,$i,$val['total_occupancy']);
                        $i++;
                        $sheet->setCellValueByColumnAndRow(2,$i,'TOTAL BOOKING');
                        $sheet->setCellValueByColumnAndRow(3,$i,$val['total_book']);
                        $sheet->setCellValueByColumnAndRow(4,$i,'TOTAL ROOMS');
                        $sheet->setCellValueByColumnAndRow(5,$i,$val['total_rooms']);
                        // $sheet->setCellValueByColumnAndRow(6,$i,'TOTAL PEOPLE');
                        $i += 2;
                    }
                    $file_name = 'documents/Stay_by_date_report_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                }
            }
        } elseif ($request->request_type == 'print_roomstay_report') {
            if (!(parent::checkWritePrivilege(98))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $hotelId = $request->hotel_id;
                if ($hotelId != 0) {
                    $MasterHotelQuery->where('id', $hotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();
                $check_date = date("Y-m-d", strtotime($request->filter_date));
                $html = '';

                $MisHotelData = array();
                $html = '';

                if ($request->report_type == 'book_date') {
                    $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">
                    <table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px;">
                    <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;" colspan="12"><h2>(Booking Date - '. date("d-M-Y", strtotime($check_date)) .')</h2></th></tr>
                    <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking ID</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking Date</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Guest</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Unit</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Room Details</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Check In</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Check Out</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Nights</strong></th>
                    <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Booking Source</strong></th></tr>';

                    $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                                    ->whereIn('service_name_id', $MasterHotel)
                                    ->where('created_at', 'LIKE', $check_date .'%')
                                    ->where('status', 'completed')
                                    ->orderBy('created_at', 'DESC')
                                    ->get();
                    if (!empty($OrderMaster->toArray())) {
                        foreach ($OrderMaster as $value) {
                            $room_details = json_decode($value->room_details, 1);
                            $rooms = '';
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled<br>('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A';
                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->invoice_id .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y h:i a", strtotime($value->created_at)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->customer_name .'<br>'. $value->customer_phone .'<br>'. $value->customer_email . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->service_name . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $rooms . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($value->start_date)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($value->end_date)) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $night .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->order_type .'</td>
                            </tr>';
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->where('booking_date', 'LIKE', $check_date .'%')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            // $room_details = json_decode($value->room_details, 1);
                            // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            // $rooms = '';
                            // foreach ($room_details as $room) {
                            //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            // }
                            // $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled<br>('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';

                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->order_id .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y h:i a", strtotime($value->booking_date)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->customer_name .'<br>'. $value->customer_phone .'<br>'. $value->customer_email . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $value->service_name . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $rooms . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($value->start_date)) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($value->end_date)) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $night .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $value->booking_vendor_name .'</td>
                            </tr>';
                        }
                    }
                    $html .= '</table></div></body></html>';
                } elseif ($request->report_type == 'stay_date') {
                    // $Orders = OrderMaster::where(['status' => 'completed'])
                    //         ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
                    //         ->whereIn('service_name_id', $MasterHotel)
                    //         ->where('start_date', '<=', $check_date)
                    //         ->where('end_date', '>', $check_date)
                    //         ->get();

                    $Orders = DB::table("order_masters AS OM")
                            ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                            ->where(['OM.status' => 'completed'])
                            ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                            ->whereIn('OD.service_name_id', $MasterHotel)
                            ->where('OD.start_date', '<=', $check_date)
                            ->where('OD.end_date', '>', $check_date)
                            ->select('OM.*')
                            ->groupBy('OM.id')
                            ->get();
                    if (!empty($Orders->toArray())) {
                        foreach ($Orders as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            if ($value->service_type == 'hotel') {
                                $room_request = json_decode($value->room_request, 1);
                                foreach ($room_request as $roomno) {
                                    $HotelRoom = HotelRoom::find($roomno['id']);
                                    if ($roomno['child'] > 0) {
                                        if ($roomno['child'] < $HotelRoom->children) {
                                            $total_occ += $roomno['adult'];
                                        } else {
                                            $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['adult'];
                                    }
                                }
                                $room_details = json_decode($value->room_details, 1);
                                foreach ($room_details as $room) {
                                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                }
                                $rooms = rtrim($rooms, ',');
                                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                                $days = round($difference / (60 * 60 * 24));
                                $night = ($days == 0) ? 1 : $days;
                                $start_date = date("d-M-Y", strtotime($value->start_date));
                                $end_date = date("d-M-Y", strtotime($value->end_date));
                                $hotelId = $value->service_name_id;
                                $hotelName = $value->service_name;
                            } else {
                                $OrderDetail = OrderDetail::select('service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                                if (empty($OrderDetail)) {
                                    continue;
                                }
                                $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                                $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                                $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                                $night = 1;
                                $hotelId = $OrderDetail->service_name_id;
                                $hotelName = $OrderDetail->service_name;
                                $value->total_rooms = $OrderDetail->totBooked;
                                $total_occ = $value->total_guests;
                            }
                            $total_adult = $total_occ;
                            $total_child = $value->total_guests - $total_adult;

                            $MisHotelData[$hotelId]['data'][] = array(
                                'link' => 1,
                                'invoice_id' => $value->invoice_id,
                                'oderID' => $value->id,
                                'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                                'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => $value->senior_citizen,
                                'pickup' => $value->need_pickup,
                                'unit_name' => $hotelName,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'total_adult' => $total_adult,
                                'total_child' => $total_child,
                                // 'sub_total' => $value->sub_total_price,
                                // 'gst' => $value->tax_amount,
                                // 'total_amount' => $value->total_order_price,
                                'order_type' => $value->order_type,
                                'service_type' => $value->service_type
                            );
                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + $total_adult : $total_adult;
                            $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + $total_child : $total_child;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                        }
                        foreach ($MisHotelData as $id => $val) {
                            $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                            ->where(['status' => 'completed', 'service_name_id' => $id])
                                            ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                            ->where('start_date', '<=', $check_date)
                                            ->where('end_date', '>', $check_date)
                                            ->groupBy('service_item_id')
                                            ->pluck('totBooked', 'service_item_name')->toArray();
                            $MisHotelData[$id]['rooms'] = $OrderDetail;
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->where('start_date', '<=', $check_date)
                                ->where('end_date', '>', $check_date)
                                ->where('status', 'confirmed')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            $total_occ = 0;
                            $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                            $room_response = json_decode($value->response, 1);
                            $room_request = $room_response['Booking']['RoomStay']['Room'];
                            if ($value->total_rooms > 1) {
                                foreach ($room_request as $roomno) {
                                    if ($roomno['Child'] > 0) {
                                        $add_child = 0;
                                        if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                            $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                            if (!empty($filter_res)) { $add_child = count($filter_res); }
                                        } elseif (isset($roomno['Age'])) {
                                            $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                        }
                                        if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                            $total_occ += $roomno['Adult'] + $add_child;
                                        } else {
                                            $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['Adult'];
                                    }
                                }
                            } else {
                                if ($value->total_child > 0) {
                                    $add_child = 0;
                                    if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                        $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($room_request['Age'])) {
                                        $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                    }
                                    $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                                } else {
                                    $total_occ = $value->total_adults;
                                }
                            }
                            $total_child = $value->total_guests - $total_occ;

                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                            $MisHotelData[$value->service_name_id]['data'][] = array(
                                'link' => 0,
                                'invoice_id' => $value->order_id,
                                'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                                'oderID' => $value->id,
                                'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'total_adult' => $total_occ,
                                'total_child' => $total_child,
                                // 'sub_total' => $value->sub_total_price,
                                // 'gst' => $value->tax_amount,
                                // 'total_amount' => $value->total_order_price,
                                'order_type' => $value->booking_vendor_name,
                                'service_type' => ''
                            );
                            $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                            $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                            $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                            $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;
                            $MisHotelData[$value->service_name_id]['total_adult'] = (isset($MisHotelData[$value->service_name_id]['total_adult'])) ? $MisHotelData[$value->service_name_id]['total_adult'] + $total_occ : $total_occ;
                            $MisHotelData[$value->service_name_id]['total_child'] = (isset($MisHotelData[$value->service_name_id]['total_child'])) ? $MisHotelData[$value->service_name_id]['total_child'] + $total_child : $total_child;
                        }
                    }
                    $BlockList = HotelAvailability::whereIn('hotel_id', $MasterHotel)
                                ->where(['block_date' => $check_date, 'status' => 1])
                                ->get();
                    if (!empty($BlockList->toArray())) {
                        foreach ($BlockList as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            $hotelId = $value->hotel_id;
                            $hotelName = $value->hotel_name;
                            $rooms = $value->quantity .' '. $value->room_name;
                            $start_date = date("d-m-Y", strtotime($value->block_date));
                            $end_date = date("d-m-Y", strtotime($start_date .'+ 1 Days'));

                            $MisHotelData[$hotelId]['data'][] = array(
                                'link' => 0,
                                'invoice_id' => 'N/A',
                                'oderID' => '',
                                'invoice_slno' => 'N/A',
                                'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                                'guest_name' => $value->block_reason,
                                'guest_phone' => '',
                                'guest_email' => '',
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $hotelName,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => 1,
                                'total_adult' => 0,
                                'total_child' => 0,
                                'order_type' => "Blocked",
                                'service_type' => ''
                            );
                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->quantity : $value->quantity;
                            $MisHotelData[$hotelId]['rooms'][$value->room_name] = (isset($MisHotelData[$hotelId]['rooms'][$value->room_name])) ? $MisHotelData[$hotelId]['rooms'][$value->room_name] + $value->quantity : $value->quantity;
                            $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + 0 : 0;
                            $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + 0 : 0;
                        }
                    }
                    $FullBlockList = BlockedHotel::whereIn('hotel_id', $MasterHotel)
                                ->where(['block_date' => $check_date])
                                ->get();
                    if (!empty($FullBlockList->toArray())) {
                        foreach ($FullBlockList as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            $hotelId = $value->hotel_id;
                            $hotelName = $value->hotel_name;
                            $rooms = '';
                            $MasterInventory = DB::table("master_inventory as MI")
                                            ->join("hotel_rooms as HR", "MI.room_id", "=", "HR.id")
                                            ->whereIn("MI.room_id", explode(',', $value->rooms))
                                            ->where("MI.date", $value->block_date)
                                            ->pluck('MI.total_available', 'HR.title')->toArray();
                            if (!empty($MasterInventory)) {
                                foreach ($MasterInventory as $r_name => $rQty) {
                                    $rooms .= $rQty .' '. $r_name .',';
                                    $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $rQty : $rQty;
                                    $MisHotelData[$hotelId]['rooms'][$r_name] = (isset($MisHotelData[$hotelId]['rooms'][$r_name])) ? $MisHotelData[$hotelId]['rooms'][$r_name] + $rQty : $rQty;
                                }
                                // $rooms .= implode(', ', array_map(function ($v, $k) { return $k .' '. $v; },$MasterInventory));
                            } else {
                                $HotelRooms = HotelRoom::whereIn('id', explode(',', $value->rooms))->pluck('quantity', 'title')->toArray();
                                foreach ($HotelRooms as $r_name => $rQty) {
                                    $rooms .= $rQty .' '. $r_name;
                                    $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $rQty : $rQty;
                                    $MisHotelData[$hotelId]['rooms'][$r_name] = (isset($MisHotelData[$hotelId]['rooms'][$r_name])) ? $MisHotelData[$hotelId]['rooms'][$r_name] + $rQty : $rQty;
                                }
                            }
                            $rooms = rtrim($rooms, ',');
                            $start_date = date("d-m-Y", strtotime($value->block_date));
                            $end_date = date("d-m-Y", strtotime($start_date .'+ 1 Days'));

                            $MisHotelData[$hotelId]['data'][] = array(
                                'link' => 0,
                                'invoice_id' => 'N/A',
                                'oderID' => '',
                                'invoice_slno' => 'N/A',
                                'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                                'guest_name' => $value->block_reason,
                                'guest_phone' => '',
                                'guest_email' => '',
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $hotelName,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => 1,
                                'total_adult' => 0,
                                'total_child' => 0,
                                'order_type' => "Blocked",
                                'service_type' => ''
                            );
                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            // $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->quantity : $value->quantity;
                            // $MisHotelData[$hotelId]['rooms'][$value->room_name] = (isset($MisHotelData[$hotelId]['rooms'][$value->room_name])) ? $MisHotelData[$hotelId]['rooms'][$value->room_name] + $value->quantity : $value->quantity;
                            $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + 0 : 0;
                            $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + 0 : 0;
                        }
                    }
                    foreach ($MisHotelData as $key => $val) {

                        $html .= '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px; margin-bottom: 20px;">
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;" colspan="11"><h2>'. $val['name'] .' (Stay by Date - '. date("d-M-Y", strtotime($check_date)) .')</h2></th>
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Booking ID</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Guest</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Room Details</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Check In</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Check Out</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Nights</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Adult</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Child</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Booking Source</strong></th></tr>';
                        foreach($val['data'] as $details) {
                            $src = ($details['sr_citizen'] == 1) ? '(Sr. Citizen) ' : '';
                            $pckup = ($details['pickup'] == 'Yes') ? '(Pickup Required)' : '';
                            $ser_type = ($details['service_type'] == 'tour') ? '<br>(Package)' : '';
                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['invoice_id'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['guest_name'] .'<br>'. $details['guest_phone'] .'<br>'. $details['guest_email'] . '<br>'. $src . $pckup .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['rooms'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($details['check_in'])) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($details['check_out'])) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['nights'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['total_adult'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['total_child'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['order_type'] . $ser_type .'</td></tr>';
                        }
                        $html .= '<tr style="font-size:14px;"><th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;" colspan="6">Total Bookings:'. $val['total_book']  .' | '. implode(' | ', array_map(function ($v, $k) { return $k.':'.$v; },$MisHotelData[$key]['rooms'],array_keys($MisHotelData[$key]['rooms']))) .' | Total Booked Rooms:'. $val['total_rooms'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $val['total_adult'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $val['total_child'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;"></th>
                        </tr></table>';

                    }
                    $html .= '</div></body></html>';
                }

                $file = 'documents/Hotel_room_stay_report_' . date("d-m-Y h-i-a") . '.pdf';
                $pdfname = public_path($file);
                PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                $responce['status'] = 1;
                $responce['file_path'] = $file;
            }
        } elseif ($request->request_type == 'export_roomstay_report') {
            if (!(parent::checkWritePrivilege(98))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $hotelId = $request->hotel_id;
                if ($hotelId != 0) {
                    $MasterHotelQuery->where('id', $hotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();
                $check_date = date("Y-m-d", strtotime($request->filter_date));
                $html = '';
                $MisHotelData = array();

                if ($request->report_type == 'book_date') {

                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = 9;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'(Booking Date - '. date("d-M-Y", strtotime($check_date)) .')');

                    $sheet->setCellValueByColumnAndRow(1,2,'Booking ID');
                    $sheet->setCellValueByColumnAndRow(2,2,'Booking Date');
                    $sheet->setCellValueByColumnAndRow(3,2,'Guest');
                    $sheet->setCellValueByColumnAndRow(4,2,'Unit');
                    $sheet->setCellValueByColumnAndRow(5,2,'Room Details');
                    $sheet->setCellValueByColumnAndRow(6,2,'Check In');
                    $sheet->setCellValueByColumnAndRow(7,2,'Check Out');
                    $sheet->setCellValueByColumnAndRow(8,2,'Nights');
                    $sheet->setCellValueByColumnAndRow(9,2,'Booking Source');

                    $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                                    ->whereIn('service_name_id', $MasterHotel)
                                    ->where('created_at', 'LIKE', $check_date .'%')
                                    ->where('status', '!=', 'partially-cancelled')
                                    ->orderBy('created_at', 'DESC')
                                    ->get();
                    if (!empty($OrderMaster->toArray())) {
                        $i = 3;
                        foreach ($OrderMaster as $value) {
                            $room_details = json_decode($value->room_details, 1);
                            $rooms = '';
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled , ('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';
                            $inv_slno = !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A';

                            $sheet->setCellValueByColumnAndRow(1,$i,$value->invoice_id);
                            $sheet->setCellValueByColumnAndRow(2,$i,date("d-M-Y h:i a", strtotime($value->created_at)));
                            $sheet->setCellValueByColumnAndRow(3,$i,$value->customer_name .' , '. $value->customer_phone .' , '. $value->customer_email);
                            $sheet->setCellValueByColumnAndRow(4,$i,$value->service_name);
                            $sheet->setCellValueByColumnAndRow(5,$i,$rooms);
                            $sheet->setCellValueByColumnAndRow(6,$i,date("d-M-Y", strtotime($value->start_date)));
                            $sheet->setCellValueByColumnAndRow(7,$i,date("d-M-Y", strtotime($value->end_date)));
                            $sheet->setCellValueByColumnAndRow(8,$i,$night);
                            $sheet->setCellValueByColumnAndRow(9,$i,$value->order_type);
                            $i++;
                        }

                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->where('booking_date', 'LIKE', $check_date .'%')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            // $room_details = json_decode($value->room_details, 1);
                            // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            // $rooms = '';
                            // foreach ($room_details as $room) {
                            //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            // }
                            // $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled , ('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';

                            $sheet->setCellValueByColumnAndRow(1,$i,$value->order_id);
                            $sheet->setCellValueByColumnAndRow(2,$i,date("d-M-Y h:i a", strtotime($value->booking_date)));
                            $sheet->setCellValueByColumnAndRow(3,$i,$value->customer_name .' , '. $value->customer_phone .' , '. $value->customer_email);
                            $sheet->setCellValueByColumnAndRow(4,$i,$value->service_name);
                            $sheet->setCellValueByColumnAndRow(5,$i,$rooms);
                            $sheet->setCellValueByColumnAndRow(6,$i,date("d-M-Y", strtotime($value->start_date)));
                            $sheet->setCellValueByColumnAndRow(7,$i,date("d-M-Y", strtotime($value->end_date)));
                            $sheet->setCellValueByColumnAndRow(8,$i,$night);
                            $sheet->setCellValueByColumnAndRow(9,$i,$value->booking_vendor_name);
                            $i++;
                        }
                    }
                    $file_name = 'documents/Booking_report_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } elseif ($request->report_type == 'stay_date') {
                    // $Orders = OrderMaster::where(['status' => 'completed'])
                    //         ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
                    //         ->whereIn('service_name_id', $MasterHotel)
                    //         ->where('start_date', '<=', $check_date)
                    //         ->where('end_date', '>', $check_date)
                    //         ->get();

                    $Orders = DB::table("order_masters AS OM")
                            ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                            ->where(['OM.status' => 'completed'])
                            ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                            ->whereIn('OD.service_name_id', $MasterHotel)
                            ->where('OD.start_date', '<=', $check_date)
                            ->where('OD.end_date', '>', $check_date)
                            ->select('OM.*')
                            ->groupBy('OM.id')
                            ->get();
                    if (!empty($Orders->toArray())) {
                        foreach ($Orders as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            if ($value->service_type == 'hotel') {
                                $room_request = json_decode($value->room_request, 1);
                                foreach ($room_request as $roomno) {
                                    $HotelRoom = HotelRoom::find($roomno['id']);
                                    if ($roomno['child'] > 0) {
                                        if ($roomno['child'] < $HotelRoom->children) {
                                            $total_occ += $roomno['adult'];
                                        } else {
                                            $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['adult'];
                                    }
                                }
                                $room_details = json_decode($value->room_details, 1);
                                foreach ($room_details as $room) {
                                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                                }
                                $rooms = rtrim($rooms, ',');
                                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                                $days = round($difference / (60 * 60 * 24));
                                $night = ($days == 0) ? 1 : $days;
                                $start_date = date("d-M-Y", strtotime($value->start_date));
                                $end_date = date("d-M-Y", strtotime($value->end_date));
                                $hotelId = $value->service_name_id;
                                $hotelName = $value->service_name;
                            } else {
                                $OrderDetail = OrderDetail::select('service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                                if (empty($OrderDetail)) {
                                    continue;
                                }
                                $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                                $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                                $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                                $night = 1;
                                $hotelId = $OrderDetail->service_name_id;
                                $hotelName = $OrderDetail->service_name;
                                $value->total_rooms = $OrderDetail->totBooked;
                                $total_occ = $value->total_guests;
                            }
                            $total_adult = $total_occ;
                            $total_child = $value->total_guests - $total_adult;

                            $MisHotelData[$hotelId]['data'][] = array(
                                'link' => 1,
                                'invoice_id' => $value->invoice_id,
                                'oderID' => $value->id,
                                'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                                'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => $value->senior_citizen,
                                'pickup' => $value->need_pickup,
                                'unit_name' => $hotelName,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'total_adult' => $total_adult,
                                'total_child' => $total_child,
                                // 'sub_total' => $value->sub_total_price,
                                // 'gst' => $value->tax_amount,
                                // 'total_amount' => $value->total_order_price,
                                'order_type' => $value->order_type,
                                'service_type' => $value->service_type

                            );
                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + $total_adult : $total_adult;
                            $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + $total_child : $total_child;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                        }
                        foreach ($MisHotelData as $id => $val) {
                            $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                            ->where(['status' => 'completed', 'service_name_id' => $id])
                                            ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                            ->where('start_date', '<=', $check_date)
                                            ->where('end_date', '>', $check_date)
                                            ->groupBy('service_item_id')
                                            ->pluck('totBooked', 'service_item_name')->toArray();
                            $MisHotelData[$id]['rooms'] = $OrderDetail;
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->where('start_date', '<=', $check_date)
                                ->where('end_date', '>', $check_date)
                                ->where('status', 'confirmed')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                            $total_occ = 0;
                            $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                            $room_response = json_decode($value->response, 1);
                            $room_request = $room_response['Booking']['RoomStay']['Room'];
                            if ($value->total_rooms > 1) {
                                foreach ($room_request as $roomno) {
                                    if ($roomno['Child'] > 0) {
                                        $add_child = 0;
                                        if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                            $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                            if (!empty($filter_res)) { $add_child = count($filter_res); }
                                        } elseif (isset($roomno['Age'])) {
                                            $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                        }
                                        if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                            $total_occ += $roomno['Adult'] + $add_child;
                                        } else {
                                            $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['Adult'];
                                    }
                                }
                            } else {
                                if ($value->total_child > 0) {
                                    $add_child = 0;
                                    if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                        $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($room_request['Age'])) {
                                        $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                    }
                                    $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                                } else {
                                    $total_occ = $value->total_adults;
                                }
                            }
                            $total_child = $value->total_guests - $total_occ;

                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                            $MisHotelData[$value->service_name_id]['data'][] = array(
                                'link' => 0,
                                'invoice_id' => $value->order_id,
                                'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                                'oderID' => $value->id,
                                'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                'nights' => $night,
                                'occupancy' => $total_occ,
                                'total_adult' => $total_occ,
                                'total_child' => $total_child,
                                // 'sub_total' => $value->sub_total_price,
                                // 'gst' => $value->tax_amount,
                                // 'total_amount' => $value->total_order_price,
                                'order_type' => $value->booking_vendor_name,
                                'service_type' => ''
                            );
                            $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                            $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                            $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                            $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;
                            $MisHotelData[$value->service_name_id]['total_adult'] = (isset($MisHotelData[$value->service_name_id]['total_adult'])) ? $MisHotelData[$value->service_name_id]['total_adult'] + $total_occ : $total_occ;
                            $MisHotelData[$value->service_name_id]['total_child'] = (isset($MisHotelData[$value->service_name_id]['total_child'])) ? $MisHotelData[$value->service_name_id]['total_child'] + $total_child : $total_child;
                        }
                    }
                    $BlockList = HotelAvailability::whereIn('hotel_id', $MasterHotel)
                                ->where(['block_date' => $check_date, 'status' => 1])
                                ->get();
                    if (!empty($BlockList->toArray())) {
                        foreach ($BlockList as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            $hotelId = $value->hotel_id;
                            $hotelName = $value->hotel_name;
                            $rooms = $value->quantity .' '. $value->room_name;
                            $start_date = date("d-m-Y", strtotime($value->block_date));
                            $end_date = date("d-m-Y", strtotime($start_date .'+ 1 Days'));

                            $MisHotelData[$hotelId]['data'][] = array(
                                'link' => 0,
                                'invoice_id' => 'N/A',
                                'oderID' => '',
                                'invoice_slno' => 'N/A',
                                'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                                'guest_name' => $value->block_reason,
                                'guest_phone' => '',
                                'guest_email' => '',
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $hotelName,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => 1,
                                'total_adult' => 0,
                                'total_child' => 0,
                                'order_type' => "Blocked",
                                'service_type' => ''
                            );
                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->quantity : $value->quantity;
                            $MisHotelData[$hotelId]['rooms'][$value->room_name] = (isset($MisHotelData[$hotelId]['rooms'][$value->room_name])) ? $MisHotelData[$hotelId]['rooms'][$value->room_name] + $value->quantity : $value->quantity;
                            $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + 0 : 0;
                            $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + 0 : 0;
                        }
                    }
                    $FullBlockList = BlockedHotel::whereIn('hotel_id', $MasterHotel)
                                ->where(['block_date' => $check_date])
                                ->get();
                    if (!empty($FullBlockList->toArray())) {
                        foreach ($FullBlockList as $key => $value) {
                            $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                            $hotelId = $value->hotel_id;
                            $hotelName = $value->hotel_name;
                            $rooms = '';
                            $MasterInventory = DB::table("master_inventory as MI")
                                            ->join("hotel_rooms as HR", "MI.room_id", "=", "HR.id")
                                            ->whereIn("MI.room_id", explode(',', $value->rooms))
                                            ->where("MI.date", $value->block_date)
                                            ->pluck('MI.total_available', 'HR.title')->toArray();
                            if (!empty($MasterInventory)) {
                                foreach ($MasterInventory as $r_name => $rQty) {
                                    $rooms .= $rQty .' '. $r_name .',';
                                    $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $rQty : $rQty;
                                    $MisHotelData[$hotelId]['rooms'][$r_name] = (isset($MisHotelData[$hotelId]['rooms'][$r_name])) ? $MisHotelData[$hotelId]['rooms'][$r_name] + $rQty : $rQty;
                                }
                                // $rooms .= implode(', ', array_map(function ($v, $k) { return $k .' '. $v; },$MasterInventory));
                            } else {
                                $HotelRooms = HotelRoom::whereIn('id', explode(',', $value->rooms))->pluck('quantity', 'title')->toArray();
                                foreach ($HotelRooms as $r_name => $rQty) {
                                    $rooms .= $rQty .' '. $r_name;
                                    $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $rQty : $rQty;
                                    $MisHotelData[$hotelId]['rooms'][$r_name] = (isset($MisHotelData[$hotelId]['rooms'][$r_name])) ? $MisHotelData[$hotelId]['rooms'][$r_name] + $rQty : $rQty;
                                }
                            }
                            $rooms = rtrim($rooms, ',');
                            $start_date = date("d-m-Y", strtotime($value->block_date));
                            $end_date = date("d-m-Y", strtotime($start_date .'+ 1 Days'));

                            $MisHotelData[$hotelId]['data'][] = array(
                                'link' => 0,
                                'invoice_id' => 'N/A',
                                'oderID' => '',
                                'invoice_slno' => 'N/A',
                                'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                                'guest_name' => $value->block_reason,
                                'guest_phone' => '',
                                'guest_email' => '',
                                'sr_citizen' => 0,
                                'pickup' => 'No',
                                'unit_name' => $hotelName,
                                'rooms' => $rooms,
                                'check_in' => $start_date,
                                'check_out' => $end_date,
                                'nights' => 1,
                                'total_adult' => 0,
                                'total_child' => 0,
                                'order_type' => "Blocked",
                                'service_type' => ''
                            );
                            $MisHotelData[$hotelId]['name'] = $hotelName;
                            $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                            $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                            // $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->quantity : $value->quantity;
                            // $MisHotelData[$hotelId]['rooms'][$value->room_name] = (isset($MisHotelData[$hotelId]['rooms'][$value->room_name])) ? $MisHotelData[$hotelId]['rooms'][$value->room_name] + $value->quantity : $value->quantity;
                            $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + 0 : 0;
                            $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + 0 : 0;
                        }
                    }
                    foreach ($MisHotelData as $key => $val) {

                        $html .= '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px; margin-bottom: 20px;">
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;" colspan="11"><h2>'. $val['name'] .' (Stay by Date - '. date("d-M-Y", strtotime($check_date)) .')</h2></th>
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Booking ID</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Guest</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Room Details</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Check In</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Check Out</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Nights</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Adult</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Child</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000; padding:5px;"><strong>Booking Source</strong></th></tr>';
                        foreach($val['data'] as $details) {
                            $src = ($details['sr_citizen'] == 1) ? '(Sr. Citizen) ' : '';
                            $pckup = ($details['pickup'] == 'Yes') ? '(Pickup Required)' : '';
                            $ser_type = ($details['service_type'] == 'tour') ? '<br>(Package)' : '';
                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['invoice_id'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['guest_name'] .'<br>'. $details['guest_phone'] .'<br>'. $details['guest_email'] . '<br>'. $src . $pckup .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['rooms'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($details['check_in'])) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($details['check_out'])) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['nights'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['total_adult'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['total_child'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['order_type'] . $ser_type .'</td></tr>';
                        }
                        $html .= '<tr style="font-size:14px;"><th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;" colspan="6">Total Bookings:'. $val['total_book']  .' | '. implode(' | ', array_map(function ($v, $k) { return $k.':'.$v; },$MisHotelData[$key]['rooms'],array_keys($MisHotelData[$key]['rooms']))) .' | Total Booked Rooms:'. $val['total_rooms'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $val['total_adult'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $val['total_child'] .'</th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;"></th>
                        </tr></table>';

                    }
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = 9;

                    $i = 1;
                    foreach ($MisHotelData as $key => $val) {
                        $sheet->mergeCellsByColumnAndRow(1, $i, $total_column, $i);
                        $sheet->setCellValueByColumnAndRow(1,$i,$val['name'] .' (Stay by Date - '. date("d-M-Y", strtotime($check_date)) .')');
                        $i++;

                        $sheet->setCellValueByColumnAndRow(1,$i,'Booking ID');
                        $sheet->setCellValueByColumnAndRow(2,$i,'Guest');
                        $sheet->setCellValueByColumnAndRow(3,$i,'Room Details');
                        $sheet->setCellValueByColumnAndRow(4,$i,'Check In');
                        $sheet->setCellValueByColumnAndRow(5,$i,'Check Out');
                        $sheet->setCellValueByColumnAndRow(6,$i,'Nights');
                        $sheet->setCellValueByColumnAndRow(7,$i,'Adult');
                        $sheet->setCellValueByColumnAndRow(8,$i,'Child');
                        $sheet->setCellValueByColumnAndRow(9,$i,'Booking Source');
                        $i++;

                        foreach($val['data'] as $details) {
                            $src = ($details['sr_citizen'] == 1) ? ', Sr. Citizen' : '';
                            $pckup = ($details['pickup'] == 'Yes') ? ', Pickup Required' : '';
                            $ser_type = ($details['service_type'] == 'tour') ? ', Package' : '';
                            $sheet->setCellValueByColumnAndRow(1,$i,$details['invoice_id']);
                            $sheet->setCellValueByColumnAndRow(2,$i,$details['guest_name'] .' , '. $details['guest_phone'] .' , '. $details['guest_email'] . $src . $pckup);
                            $sheet->setCellValueByColumnAndRow(3,$i,$details['rooms']);
                            $sheet->setCellValueByColumnAndRow(4,$i,date("d-M-Y", strtotime($details['check_in'])));
                            $sheet->setCellValueByColumnAndRow(5,$i,date("d-M-Y", strtotime($details['check_out'])));
                            $sheet->setCellValueByColumnAndRow(6,$i,$details['nights']);
                            $sheet->setCellValueByColumnAndRow(7,$i,$details['total_adult']);
                            $sheet->setCellValueByColumnAndRow(8,$i,$details['total_child']);
                            $sheet->setCellValueByColumnAndRow(9,$i,$details['order_type'] . $ser_type);
                            $i++;
                        }
                        $sheet->mergeCellsByColumnAndRow(1, $i, 6, $i);
                        $sheet->setCellValueByColumnAndRow(1,$i,'Total Bookings:'. $val['total_book']  .' | '. implode(' | ', array_map(function ($v, $k) { return $k.':'.$v; },$MisHotelData[$key]['rooms'],array_keys($MisHotelData[$key]['rooms']))) .' | Total Booked Rooms:'. $val['total_rooms']);
                        $sheet->setCellValueByColumnAndRow(7,$i,$val['total_adult']);
                        $sheet->setCellValueByColumnAndRow(8,$i,$val['total_child']);
                        $i += 2;
                    }
                    $file_name = 'documents/Hotel_room_stay_report_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                }
            }
        } elseif ($request->request_type == 'print_cancel_report') {
            if (!(parent::checkWritePrivilege(87))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $HotelId = $request->hotel_id;
                if ($HotelId != 0) {
                    $MasterHotelQuery->where('id', $HotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();

                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $html = '';

                    $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">';
                    $MisHotelData = array();
                    // $Orders = OrderMaster::where(['service_type' => 'hotel', 'status' => 'cancelled', 'payment_status' => 'success'])
                    //             ->whereIn('service_name_id', $MasterHotel)
                    //             ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                    //             ->orderBy('cancel_date', 'DESC')
                    //             ->get();

                    $Orders = DB::table('order_masters AS OM')
                                ->join('customer_refunds AS CR', 'OM.invoice_id', '=', 'CR.invoice_id')
                                ->where(['OM.service_type' => 'hotel', 'OM.status' => 'cancelled', 'OM.payment_status' => 'success'])
                                ->whereIn('OM.service_name_id', $MasterHotel)
                                ->where('CR.refund_status', 'success')
                                ->whereBetween('OM.cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                                ->select('OM.*', 'CR.updated_at AS refund_time')
                                ->orderBy('OM.cancel_date', 'DESC')
                                ->get();
                    if (!empty($Orders->toArray())) {
                        foreach ($Orders as $key => $value) {
                            $room_details = json_decode($value->room_details, 1);
                            $rooms = '';
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;

                            $MisHotelData[$value->service_name_id]['data'][] = array(
                                'invoice_id' => $value->invoice_id,
                                'book_date' => date("d-M-Y", strtotime($value->created_at)),
                                'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                                'cancel_time' => date("h:i a", strtotime($value->cancel_date)),
                                'refund_time' => date("d-M-Y h:i a", strtotime($value->refund_time)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                'nights' => $night,
                                'total_amount' => $value->total_order_price,
                                'refund_amount' => $value->refund_amount,
                                'order_type' => $value->order_type,
                            );
                            $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                        }
                    }
                    $MmtOrders = DB::table('mmt_order_masters')
                                ->whereIn('service_name_id', $MasterHotel)
                                ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                                ->where('status', 'cancelled')
                                ->orderBy('cancel_date', 'DESC')
                                ->get();
                    if (!empty($MmtOrders->toArray())) {
                        foreach ($MmtOrders as $key => $value) {
                            // $room_details = json_decode($value->room_details, 1);
                            // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;

                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;

                            $MisHotelData[$value->service_name_id]['data'][] = array(
                                'invoice_id' => $value->order_id,
                                'book_date' => date("d-M-Y", strtotime($value->booking_date)),
                                'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                                'cancel_time' => date("h:i a", strtotime($value->last_modified_time)),
                                'refund_time' => date("h:i a", strtotime($value->last_modified_time)),
                                'guest_name' => $value->customer_name,
                                'guest_phone' => $value->customer_phone,
                                'guest_email' => $value->customer_email,
                                'unit_name' => $value->service_name,
                                'rooms' => $rooms,
                                'check_in' => date("d-M-Y", strtotime($value->start_date)),
                                'check_out' => date("d-M-Y", strtotime($value->end_date)),
                                'nights' => $night,
                                'total_amount' => $value->total_order_price,
                                'refund_amount' => $value->refund_amount,
                                'order_type' => $value->booking_vendor_name,
                            );
                            $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                        }
                    }
                    foreach ($MisHotelData as $key => $val) {

                        $html .= '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px; margin-bottom: 20px;">
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;" colspan="13"><h2>'. $val['name'] .'</h2></th></tr>
                        <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Booking ID</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Booking Date</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Cancel Date</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Cancel Time</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Refund Time</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Guest</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Room Details</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Check In</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Check Out</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Nights</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Paid Amount</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Refund Amount</strong></th>
                        <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;padding:5px;"><strong>Booking Source</strong></th></tr>';
                        foreach($val['data'] as $details) {
                            $html .= '<tr style="font-size:14px;">
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['invoice_id'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['book_date'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['cancel_date'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['cancel_time'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['refund_time'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['guest_name'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . $details['rooms'] . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">' . date("d-M-Y", strtotime($details['check_in'])) . '</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. date("d-M-Y", strtotime($details['check_out'])) .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $night .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['total_amount'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['refund_amount'] .'</td>
                            <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $details['order_type'] .'</td></tr>';
                        }
                        $html .= '</table>';
                    }

                    $html .= date("d-m-Y h:i a") .'</div></body></html>';

                $file = 'documents/Cancel_report_' . date("d-m-Y h-i-a") . '.pdf';
                $pdfname = public_path($file);
                PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                // echo $this->site . $file;
                // exit;
                $responce['status'] = 1;
                $responce['file_path'] = $file;
                // return response()->download($pdfname)->deleteFileAfterSend(true);
            }
        } elseif ($request->request_type == 'export_cancel_report') {
            if (!(parent::checkWritePrivilege(87))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $HotelId = $request->hotel_id;
                if ($HotelId != 0) {
                    $MasterHotelQuery->where('id', $HotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();

                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));

                $MisHotelData = array();
                // $Orders = OrderMaster::where(['service_type' => 'hotel', 'status' => 'cancelled', 'payment_status' => 'success'])
                //             ->whereIn('service_name_id', $MasterHotel)
                //             ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                //             ->orderBy('cancel_date', 'DESC')
                //             ->get();

                $Orders = DB::table('order_masters AS OM')
                        ->join('customer_refunds AS CR', 'OM.invoice_id', '=', 'CR.invoice_id')
                        ->where(['OM.service_type' => 'hotel', 'OM.status' => 'cancelled', 'OM.payment_status' => 'success'])
                        ->whereIn('OM.service_name_id', $MasterHotel)
                        ->where('CR.refund_status', 'success')
                        ->whereBetween('OM.cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                        ->select('OM.*', 'CR.updated_at AS refund_time')
                        ->orderBy('OM.cancel_date', 'DESC')
                        ->get();

                if (!empty($Orders->toArray())) {
                    foreach ($Orders as $key => $value) {
                        $room_details = json_decode($value->room_details, 1);
                        $rooms = '';
                        foreach ($room_details as $room) {
                            $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                        }
                        $rooms = rtrim($rooms, ',');
                        $difference = strtotime($value->end_date) - strtotime($value->start_date);
                        $days = round($difference / (60 * 60 * 24));
                        $night = ($days == 0) ? 1 : $days;

                        $MisHotelData[$value->service_name_id]['data'][] = array(
                            'invoice_id' => $value->invoice_id,
                            'book_date' => date("d-M-Y", strtotime($value->created_at)),
                            'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                            'cancel_time' => date("h:i a", strtotime($value->cancel_date)),
                            'refund_time' => date("d-M-Y h:i a", strtotime($value->refund_time)),
                            'guest_name' => $value->customer_name,
                            'guest_phone' => $value->customer_phone,
                            'guest_email' => $value->customer_email,
                            'unit_name' => $value->service_name,
                            'rooms' => $rooms,
                            'check_in' => date("d-M-Y", strtotime($value->start_date)),
                            'check_out' => date("d-M-Y", strtotime($value->end_date)),
                            'nights' => $night,
                            'total_amount' => $value->total_order_price,
                            'refund_amount' => $value->refund_amount,
                            'order_type' => $value->order_type,
                        );
                        $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                    }
                }
                $MmtOrders = DB::table('mmt_order_masters')
                            ->whereIn('service_name_id', $MasterHotel)
                            ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                            ->where('status', 'cancelled')
                            ->orderBy('cancel_date', 'DESC')
                            ->get();
                if (!empty($MmtOrders->toArray())) {
                    foreach ($MmtOrders as $key => $value) {
                        // $room_details = json_decode($value->room_details, 1);
                        // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                        $rooms = $value->total_rooms .' '. $value->RoomTypeName;

                        $difference = strtotime($value->end_date) - strtotime($value->start_date);
                        $days = round($difference / (60 * 60 * 24));
                        $night = ($days == 0) ? 1 : $days;

                        $MisHotelData[$value->service_name_id]['data'][] = array(
                            'invoice_id' => $value->order_id,
                            'book_date' => date("d-M-Y", strtotime($value->booking_date)),
                            'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                            'cancel_time' => date("h:i a", strtotime($value->last_modified_time)),
                            'refund_time' => date("d-M-Y h:i a", strtotime($value->last_modified_time)),
                            'guest_name' => $value->customer_name,
                            'guest_phone' => $value->customer_phone,
                            'guest_email' => $value->customer_email,
                            'unit_name' => $value->service_name,
                            'rooms' => $rooms,
                            'check_in' => date("d-M-Y", strtotime($value->start_date)),
                            'check_out' => date("d-M-Y", strtotime($value->end_date)),
                            'nights' => $night,
                            'total_amount' => $value->total_order_price,
                            'refund_amount' => $value->refund_amount,
                            'order_type' => $value->booking_vendor_name,
                        );
                        $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                    }
                }
                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = 13;
                $i = 1;

                foreach ($MisHotelData as $key => $val) {

                    $sheet->mergeCellsByColumnAndRow(1, $i, $total_column, $i);
                    $sheet->setCellValueByColumnAndRow(1,$i,'Cancel Report '. $val['name'] .' ('. date("d-M-Y", strtotime($start_date)) .' - '. date("d-M-Y", strtotime($end_date)) .')');
                    $i++;

                    $sheet->setCellValueByColumnAndRow(1,$i,'Booking ID');
                    $sheet->setCellValueByColumnAndRow(2,$i,'Booking date');
                    $sheet->setCellValueByColumnAndRow(3,$i,'Cancel date');
                    $sheet->setCellValueByColumnAndRow(4,$i,'Cancel Time');
                    $sheet->setCellValueByColumnAndRow(5,$i,'Refund Time');
                    $sheet->setCellValueByColumnAndRow(6,$i,'Guest');
                    $sheet->setCellValueByColumnAndRow(7,$i,'Room Details');
                    $sheet->setCellValueByColumnAndRow(8,$i,'Check In');
                    $sheet->setCellValueByColumnAndRow(9,$i,'Check Out');
                    $sheet->setCellValueByColumnAndRow(10,$i,'Nights');
                    $sheet->setCellValueByColumnAndRow(11,$i,'Paid Amount');
                    $sheet->setCellValueByColumnAndRow(12,$i,'Refund Amount');
                    $sheet->setCellValueByColumnAndRow(13,$i,'Booking Source');
                    $i++;

                    foreach($val['data'] as $details) {
                        $sheet->setCellValueByColumnAndRow(1,$i,$details['invoice_id']);
                        $sheet->setCellValueByColumnAndRow(2,$i,$details['book_date']);
                        $sheet->setCellValueByColumnAndRow(3,$i,$details['cancel_date']);
                        $sheet->setCellValueByColumnAndRow(4,$i,$details['cancel_time']);
                        $sheet->setCellValueByColumnAndRow(5,$i,$details['refund_time']);
                        $sheet->setCellValueByColumnAndRow(6,$i,$details['guest_name']);
                        $sheet->setCellValueByColumnAndRow(7,$i,$details['rooms']);
                        $sheet->setCellValueByColumnAndRow(8,$i,date("d-M-Y", strtotime($details['check_in'])));
                        $sheet->setCellValueByColumnAndRow(9,$i,date("d-M-Y", strtotime($details['check_out'])));
                        $sheet->setCellValueByColumnAndRow(10,$i,$night);
                        $sheet->setCellValueByColumnAndRow(11,$i,$details['total_amount']);
                        $sheet->setCellValueByColumnAndRow(12,$i,$details['refund_amount']);
                        $sheet->setCellValueByColumnAndRow(13,$i,$details['order_type']);
                        $i++;
                    }
                    $i++;
                }
                $file_name = 'documents/Cancel_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'export_cancel_custom_report') {
            if (!(parent::checkWritePrivilege(87))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $HotelId = $request->hotel_id;
                if ($HotelId != 0) {
                    $MasterHotelQuery->where('id', $HotelId);
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();

                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $html = '';

                $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">';
                $MisHotelData = array();
                // $Orders = OrderMaster::where(['service_type' => 'hotel', 'status' => 'cancelled', 'payment_status' => 'success'])
                //             ->whereIn('service_name_id', $MasterHotel)
                //             ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                //             ->orderBy('cancel_date', 'DESC')
                //             ->get();

                $Orders = DB::table('order_masters AS OM')
                        ->join('customer_refunds AS CR', 'OM.invoice_id', '=', 'CR.invoice_id')
                        ->where(['OM.service_type' => 'hotel', 'OM.status' => 'cancelled', 'OM.payment_status' => 'success'])
                        ->whereIn('OM.service_name_id', $MasterHotel)
                        ->where('CR.refund_status', 'success')
                        ->whereBetween('OM.cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                        ->select('OM.*', 'CR.updated_at AS refund_time')
                        ->orderBy('OM.cancel_date', 'DESC')
                        ->get();

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = 12;

                // $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                // $sheet->setCellValueByColumnAndRow(1,1,'(Cancel Date - '. date("d-M-Y", strtotime($check_date)) .')');

                $sheet->setCellValueByColumnAndRow(1,1,'Cancel Date');
                $sheet->setCellValueByColumnAndRow(2,1,'Refund Date');
                $sheet->setCellValueByColumnAndRow(3,1,'Booking ID');
                $sheet->setCellValueByColumnAndRow(4,1,'Invoice Slno');
                $sheet->setCellValueByColumnAndRow(5,1,'Customer Name');
                $sheet->setCellValueByColumnAndRow(6,1,'GST Details');
                $sheet->setCellValueByColumnAndRow(7,1,'Unit');
                $sheet->setCellValueByColumnAndRow(8,1,'Sub Total');
                $sheet->setCellValueByColumnAndRow(9,1,'CGST');
                $sheet->setCellValueByColumnAndRow(10,1,'SGST');
                $sheet->setCellValueByColumnAndRow(11,1,'IGST');
                $sheet->setCellValueByColumnAndRow(12,1,'Total Amount');
                $i = 2;$grandTotal = 0;
                if (!empty($Orders->toArray())) {
                    foreach ($Orders as $key => $value) {
                        $inv_slno = !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A';
                        $gst = round($value->refund_tax / 2);
                        $grandTotal += $value->refund_amount;
                        $sub_total = $value->refund_amount - $value->refund_tax;

                        $sheet->setCellValueByColumnAndRow(1,$i,date("d.m.Y h:i a", strtotime($value->cancel_date)));
                        $sheet->setCellValueByColumnAndRow(2,$i,date("d.m.Y h:i a", strtotime($value->refund_time)));
                        $sheet->setCellValueByColumnAndRow(3,$i,$value->invoice_id);
                        $sheet->setCellValueByColumnAndRow(4,$i,$inv_slno);
                        $sheet->setCellValueByColumnAndRow(5,$i,$value->customer_name);
                        $sheet->setCellValueByColumnAndRow(6,$i,$value->gst_regd_no);
                        $sheet->setCellValueByColumnAndRow(7,$i,$value->service_name);
                        $sheet->setCellValueByColumnAndRow(8,$i,$sub_total);
                        $sheet->setCellValueByColumnAndRow(9,$i,$gst);
                        $sheet->setCellValueByColumnAndRow(10,$i,$gst);
                        $sheet->setCellValueByColumnAndRow(11,$i,'');
                        $sheet->setCellValueByColumnAndRow(12,$i,$value->refund_amount);
                        $i++;
                    }
                }
                $sheet->mergeCellsByColumnAndRow(1, $i, 10, $i);
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $sheet->setCellValueByColumnAndRow(11,$i,$grandTotal);

                $file_name = 'documents/Custom_cancel_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'print_agent_hotel_report') {
            if (!(parent::checkWritePrivilege(89))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();

                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $filter_cloumn = ($request->report_type == 'book_date') ? 'OM.created_at' : 'OM.start_date';
                $html = '';

                $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><title>Odisha Tourism</title></head><body style="color:#000;"><div style="margin:0 auto; width:760px; padding-left:10px; padding-right:10px; padding-bottom:10px; padding-top:10px; border:1px solid #333; border-radius: 4px; background:#fff;">';
                $html .= '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #000; border-radius: 4px; margin-bottom: 20px;">
                            <tr><th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Unit Name</strong></th>
                            <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Agent</strong></th>
                            <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>Room Nights</strong></th></tr>';
                $grand_total = 0;
                foreach ($MasterHotel as $hotelId) {
                    $Orders = DB::table('order_masters AS OM')
                            ->join('users AS U', 'OM.customer_id', '=', 'U.id')
                            ->select('OM.service_name', 'OM.customer_id', DB::raw('CONCAT(U.first_name, "  ", U.last_name) as agent'), DB::raw('SUM(DATEDIFF(OM.end_date, OM.start_date) * OM.total_rooms) as roomNights'))
                            ->where(['OM.status' => 'completed', 'U.role' => 3, 'U.access_type' => 'agent', 'OM.service_name_id' => $hotelId, 'OM.service_type' => 'hotel'])
                            ->whereBetween($filter_cloumn, [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                            ->groupBy('OM.customer_id')
                            ->get();
                    $unit_total = 0;
                    if (!empty($Orders->toArray())) {
                        foreach($Orders as $data) {
                            $html .= '<tr style="font-size:14px;">
                                <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $data->service_name .'</td>
                                <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $data->agent .'</td>
                                <td align="center" valign="top" style="color:#000;border-right:1px solid #000;border-bottom:1px solid #000;padding:5px;">'. $data->roomNights .'</td></tr>';
                            $unit_total += $data->roomNights;
                        }
                        $html .= '<tr><th align="center" colspan="2" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>UNIT TOTAL</strong></th>
                                <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>'. $unit_total .'</strong></th></tr>';

                    }
                    $grand_total += $unit_total;
                }
                $html .= '<tr><th align="center" colspan="2" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>GRAND TOTAL</strong></th>
                                <th align="center" valign="top" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000;"><strong>'. $grand_total .'</strong></th></tr>';
                $html .= '</table></div></body></html>';

                $file = 'documents/Order_' . time() . '.pdf';
                $pdfname = public_path($file);
                PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                // echo $this->site . $file;
                // exit;
                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file;
                // return response()->download($pdfname)->deleteFileAfterSend(true);
            }
        } elseif ($request->request_type == 'export_agent_hotel_report') {
            if (!(parent::checkWritePrivilege(89))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();

                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $filter_cloumn = ($request->report_type == 'book_date') ? 'OM.created_at' : 'OM.start_date';
                $html = '';

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $sheet->mergeCellsByColumnAndRow(1, 1, 3, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'Agent Booking Report as on ('. date("d-m-Y h:i a") .')');
                $sheet->setCellValueByColumnAndRow(1,2,'Unit Name');
                $sheet->setCellValueByColumnAndRow(2,2,'Agent');
                $sheet->setCellValueByColumnAndRow(3,2,'Room Nights');
                $sheet->setCellValueByColumnAndRow(4,2,'After Discount Price');
                $i = 3;
                $grand_total = $grand_sub_price = 0;
                foreach ($MasterHotel as $hotelId) {
                    $Orders = DB::table('order_masters AS OM')
                            ->join('users AS U', 'OM.customer_id', '=', 'U.id')
                            ->select('OM.service_name', 'OM.customer_id', DB::raw('CONCAT(U.first_name, "  ", U.last_name) as agent'), DB::raw('SUM(DATEDIFF(OM.end_date, OM.start_date) * OM.total_rooms) as roomNights'), DB::raw('SUM(sub_total_price) as subTotal'))
                            ->where(['OM.status' => 'completed', 'U.role' => 3, 'U.access_type' => 'agent', 'OM.service_name_id' => $hotelId, 'OM.service_type' => 'hotel'])
                            ->whereBetween($filter_cloumn, [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                            ->groupBy('OM.customer_id')
                            ->get();
                    $unit_total = $unit_sub_price = 0;
                    if (!empty($Orders->toArray())) {
                        foreach($Orders as $data) {
                            $unit_total += $data->roomNights;
                            $unit_sub_price += $data->subTotal;
                            $j = 1;
                            $sheet->setCellValueByColumnAndRow($j,$i,$data->service_name);
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$data->agent);
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$data->roomNights);
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$data->subTotal);
                            $i++;
                        }
                        $sheet->mergeCellsByColumnAndRow(1, $i, 2, $i);
                        $sheet->setCellValueByColumnAndRow(1,$i,'UNIT TOTAL');
                        $sheet->setCellValueByColumnAndRow(3,$i,$unit_total);
                        $sheet->setCellValueByColumnAndRow(4,$i,$unit_sub_price);
                        $i++;
                    }
                    $grand_total += $unit_total;
                    $grand_sub_price += $unit_sub_price;
                }
                $sheet->mergeCellsByColumnAndRow(1, $i, 2, $i);
                $sheet->setCellValueByColumnAndRow(1,$i,'GRAND TOTAL');
                $sheet->setCellValueByColumnAndRow(3,$i,$grand_total);
                $sheet->setCellValueByColumnAndRow(4,$i,$grand_sub_price);

                $file_name = 'documents/Agent_booking_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'get_invoice_html') {
            if ($request->platform == 'website') {
                $OrderMaster = OrderMaster::find($request->orderID);
                if (!empty($OrderMaster) && !empty($OrderMaster->invoice)) {

                    $file = 'documents/Invoice_'. $OrderMaster->invoice_id .'_'. time() . '.pdf';
                    $pdfname = public_path($file);
                    $final_html = parent::convert_image_base64($OrderMaster->invoice);
                    PDF::loadHTML(html_entity_decode($final_html))->save($pdfname);
                    // echo $this->site . $file;
                    // exit;

                    $responce['status'] = 1;
                    $responce['data'] = $this->site . $file;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invoice for this order is not available.';
                }
            } else {
                $OrderMaster = DB::table('mmt_order_masters')->find($request->orderID);
                if (!empty($OrderMaster) && !empty($OrderMaster->invoice)) {
                    $file = 'documents/Invoice_'. $OrderMaster->order_id .'_'. time() . '.pdf';
                    $pdfname = public_path($file);
                    $final_html = parent::convert_image_base64($OrderMaster->invoice);
                    PDF::loadHTML(html_entity_decode($final_html))->save($pdfname);
                    // echo $this->site . $file;
                    // exit;

                    $responce['status'] = 1;
                    $responce['data'] = $this->site . $file;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invoice for this order is not available.';
                }
            }
        } elseif ($request->request_type == 'get_confirm_html') {
            $OrderMaster = OrderMaster::find($request->orderID);
            if (!empty($OrderMaster) && !empty($OrderMaster->invoice)) {

                $file = 'documents/Confirm_voucher_'. $OrderMaster->invoice_id .'_'. time() . '.pdf';
                $pdfname = public_path($file);
                $final_html = parent::convert_image_base64($OrderMaster->confimation_voucher);
                PDF::loadHTML(html_entity_decode($final_html))->save($pdfname);
                // echo $this->site . $file;
                // exit;

                $responce['status'] = 1;
                $responce['data'] = $this->site . $file;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'Confirmation voucher for this order is not available.';
            }
        } elseif ($request->request_type == 'get_cancel_invoice_html') {
            if ($request->platform == 'website') {
                $OrderMaster = OrderMaster::find($request->orderID);
                if (!empty($OrderMaster) && !empty($OrderMaster->cancel_voucher)) {

                    $file = 'documents/Cancel_voucher_'. $OrderMaster->invoice_id .'_'. time() . '.pdf';
                    $pdfname = public_path($file);
                    $final_html = parent::convert_image_base64($OrderMaster->cancel_voucher);
                    PDF::loadHTML(html_entity_decode($final_html))->save($pdfname);
                    // echo $this->site . $file;
                    // exit;

                    $responce['status'] = 1;
                    $responce['data'] = $this->site . $file;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invoice for this order is not available.';
                }
            } else {
                $OrderMaster = DB::table('mmt_order_masters')->find($request->orderID);
                if (!empty($OrderMaster) && !empty($OrderMaster->cancel_voucher)) {
                    $file = 'documents/Invoice_'. $OrderMaster->order_id .'_'. time() . '.pdf';
                    $pdfname = public_path($file);
                    $final_html = parent::convert_image_base64($OrderMaster->cancel_voucher);
                    PDF::loadHTML(html_entity_decode($final_html))->save($pdfname);
                    // echo $this->site . $file;
                    // exit;

                    $responce['status'] = 1;
                    $responce['data'] = $this->site . $file;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Invoice for this order is not available.';
                }
            }
        } elseif ($request->request_type == 'get_estimate_html') {
            $OrderMaster = HotelEstimate::find($request->orderID);
            if (!empty($OrderMaster) && !empty($OrderMaster->invoice)) {

                $file = 'documents/Invoice_'. $OrderMaster->invoice_id .'_'. time() . '.pdf';
                $pdfname = public_path($file);
                $final_html = parent::convert_image_base64($OrderMaster->invoice);
                PDF::loadHTML(html_entity_decode($final_html))->save($pdfname);
                // echo $this->site . $file;
                // exit;

                $responce['status'] = 1;
                $responce['data'] = $this->site . $file;
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'Invoice for this order is not available.';
            }
        } elseif ($request->request_type == 'export_hotel_book_count_report') {
            if (!(parent::checkWritePrivilege(91))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $HotelList = MasterHotel::where('id', $request->hotelId)->pluck('name', 'id')->toArray();
                $start_date = date("Y-m-d", strtotime($request->check_date));
                if (!empty($HotelList)) {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $HotelId = 0;
                    $MisData = array();
                    $select = '';
                    $bookFrom = $request->book_from;
                    if ($bookFrom == 'online') {
                        $select = '(SUM(total_booked) - SUM(total_mmt_booking)) AS totBook';
                    } elseif ($bookFrom == 'mmt') {
                        $select = 'SUM(total_mmt_booking) AS totBook';
                    } elseif ($bookFrom == 'all') {
                        $select = 'SUM(total_booked) AS totBook';
                    }
                    foreach ($HotelList as $key => $value) {
                        $HotelId = $key;
                        $MisData['name'] = $value;
                        $HotelRoom = HotelRoom::where(['hotel_id' => $key, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();  // ->pluck('title', 'id')
                        if (!empty($HotelRoom)) {
                            $roomIds = array_column($HotelRoom, 'id');
                            $roomName = array_column($HotelRoom, 'title');
                            $roomQty = array_column($HotelRoom, 'quantity');
                            $MisData['rooms'] = array_combine($roomName, $roomQty);
                            $roomData = array();
                            foreach ($HotelRoom as $room) {
                                $BeforeTodayQry = MasterInventory::select('room_id', DB::raw($select))
                                            ->where('hotel_id', $key)
                                            ->where('room_id', $room['id'])
                                            ->where('date', '<', $start_date);
                                if ($vender_id == 3) {
                                    $BeforeTodayQry->where('date', '>', $this->ecoStartDate);
                                }
                                $BeforeToday = $BeforeTodayQry->first()->toArray();

                                // $BeforeToday = MasterInventory::select('room_id', DB::raw($select))
                                //             ->where('hotel_id', $key)
                                //             ->where('room_id', $room['id'])
                                //             ->where('date', '<', $start_date)
                                //             ->first()
                                //             ->toArray();
                                $MisData['before'][$room['id']] = 0;
                                if (!empty($BeforeToday['totBook'])) {
                                    $MisData['before'][$room['id']] = $BeforeToday['totBook'];
                                }

                                $AllBookedQry = MasterInventory::select('room_id', DB::raw($select))
                                        ->where('hotel_id', $key)
                                        ->where('room_id', $room['id']);
                                if ($vender_id == 3) {
                                    $AllBookedQry->where('date', '>', $this->ecoStartDate);
                                }
                                $AllBooked = $AllBookedQry->first()->toArray();

                                // $AllBooked = MasterInventory::select('room_id', DB::raw($select))
                                //             ->where('hotel_id', $key)
                                //             ->where('room_id', $room['id'])
                                //             ->first()
                                //             ->toArray();
                                $MisData['allBooked'][$room['id']] = 0;
                                if (!empty($AllBooked['totBook'])) {
                                    $MisData['allBooked'][$room['id']] = $AllBooked['totBook'];
                                }

                                $AllInitialQry = MasterInventory::select('room_id', DB::raw('SUM(initial_quantity) AS totBook'))
                                        ->where('hotel_id', $key)
                                        ->where('room_id', $room['id']);
                                if ($vender_id == 3) {
                                    $AllInitialQry->where('date', '>', $this->ecoStartDate);
                                }
                                $AllInitial = $AllInitialQry->first()->toArray();

                                // $AllInitial = MasterInventory::select('room_id', DB::raw('SUM(initial_quantity) AS totBook'))
                                //             ->where('hotel_id', $key)
                                //             ->where('room_id', $room['id'])
                                //             ->first()
                                //             ->toArray();
                                $MisData['allInitial'][$room['id']] = 0;
                                if (!empty($AllInitial['totBook'])) {
                                    $MisData['allInitial'][$room['id']] = $AllInitial['totBook'];
                                }

                                $MasterInventoryQry = MasterInventory::where('hotel_id', $key)
                                            ->where('room_id', $room['id'])
                                            ->where('date', '>=', $start_date);
                                if ($vender_id == 3) {
                                    $MasterInventoryQry->where('date', '>', $this->ecoStartDate);
                                }
                                $MasterInventory = $MasterInventoryQry->orderBy('date', 'ASC')->get();

                                // $MasterInventory = MasterInventory::where('hotel_id', $key)
                                //                 ->where('room_id', $room['id'])
                                //                 ->where('date', '>=', $start_date)
                                //                 ->orderBy('date', 'ASC')
                                //                 ->get();

                                foreach ($MasterInventory as $booked) {
                                    $total_booked = 0;
                                    if ($bookFrom == 'online') {
                                        $total_booked = $booked->total_booked - $booked->total_mmt_booking;
                                    } elseif ($bookFrom == 'mmt') {
                                        $total_booked = $booked->total_mmt_booking;
                                    } elseif ($bookFrom == 'all') {
                                        $total_booked = $booked->total_booked;
                                    }
                                    $roomData[$booked->date][$room['id']] = $total_booked;
                                }
                            }
                        }
                        $MisData['data'] = $roomData;
                    }
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = count($MisData['rooms']) + 2;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'Booking status of '. $MisData['name'] .' as on ('. date("d-m-Y h:i a") .')');
                    $sheet->mergeCells('A2:A3');
                    $sheet->setCellValueByColumnAndRow(1,2,'Tent Capacity');
                    $sheet->setCellValueByColumnAndRow(1,4,'Up to '. date("d.m.Y", strtotime($start_date .' -1 days')));
                    $j = 1;
                    $total = 0;
                    foreach($MisData['rooms'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,2,$keys);
                        $sheet->setCellValueByColumnAndRow($j,3,$x_value);
                        $total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,2,'Total');
                    $sheet->setCellValueByColumnAndRow($total_column,3,$total);
                    $j = 1;
                    $total = 0;
                    foreach($MisData['before'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,4,$x_value);
                        $total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,4,$total);

                    $i = 5;
                    foreach($MisData['data'] as $dt_key => $sheets_data){
                        // if (array_sum(array_values($sheets_data)) > 0) {
                            $j = 1;
                            $total = 0;
                            $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                            foreach ($sheets_data as $value) {
                                $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                                $total += $value;
                            }
                            $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                            $i++;
                        // }
                    }
                    $sheet->setCellValueByColumnAndRow(1,$i,'Tent Night Sold');
                    $j = 1;
                    $sold_total = 0;
                    foreach($MisData['allBooked'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                        $sold_total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,$i,$sold_total);
                    $i++;
                    $sheet->setCellValueByColumnAndRow(1,$i,'Tent Night Available');
                    $j = 1;
                    $avail_total = 0;
                    foreach($MisData['allInitial'] as $keys => $x_value) {
                    //     $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                        $avail_total += $x_value;
                    }
                    // $sheet->setCellValueByColumnAndRow($total_column,$i,$avail_total);
                    // $i++;
                    $occ_percent = ($sold_total != 0 && $avail_total != 0) ? round(($sold_total / $avail_total) * 100, 2) : 0;
                    $sheet->mergeCellsByColumnAndRow(1, $i, $total_column, $i);
                    $sheet->setCellValueByColumnAndRow(1,$i,'% of Occupancy '. $occ_percent);

                    $file_name = 'documents/Book_count_report_'. $MisData['name'] .'_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to export report. Please try again.';
                }
                // // $file = 'documents/Order_' . time() . '.pdf';
                // // $pdfname = public_path($file);
                // // PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                // echo $this->site . $file_name;
                // exit;
                // // return response()->download($csvname)->deleteFileAfterSend(true);
            }
        } elseif ($request->request_type == 'export_hotel_book_count_with_block') {
            if (!(parent::checkWritePrivilege(91))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $HotelList = MasterHotel::where('id', $request->hotelId)->pluck('name', 'id')->toArray();
                $start_date = date("Y-m-d", strtotime($request->check_date));
                if (!empty($HotelList)) {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $HotelId = 0;
                    $MisData = array();
                    $select = '';
                    $bookFrom = $request->book_from;
                    if ($bookFrom == 'online') {
                        $select = '(SUM(total_booked) + SUM(total_blocked) - SUM(total_mmt_booking)) AS totBook';
                    } elseif ($bookFrom == 'mmt') {
                        $select = '(SUM(total_mmt_booking) + SUM(total_blocked)) AS totBook';
                    } elseif ($bookFrom == 'all') {
                        $select = '(SUM(total_booked) + SUM(total_blocked)) AS totBook';
                    }
                    foreach ($HotelList as $key => $value) {
                        $HotelId = $key;
                        $MisData['name'] = $value;
                        $HotelRoom = HotelRoom::where(['hotel_id' => $key, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();  // ->pluck('title', 'id')
                        if (!empty($HotelRoom)) {
                            $roomIds = array_column($HotelRoom, 'id');
                            $roomName = array_column($HotelRoom, 'title');
                            $roomQty = array_column($HotelRoom, 'quantity');
                            $MisData['rooms'] = array_combine($roomName, $roomQty);
                            $roomData = array();
                            foreach ($HotelRoom as $room) {
                                $BeforeTodayQry = MasterInventory::select('room_id', DB::raw($select))
                                            ->where('hotel_id', $key)
                                            ->where('room_id', $room['id'])
                                            ->where('date', '<', $start_date);
                                if ($vender_id == 3) {
                                    $BeforeTodayQry->where('date', '>', $this->ecoStartDate);
                                }
                                $BeforeToday = $BeforeTodayQry->first()->toArray();

                                // $BeforeToday = MasterInventory::select('room_id', DB::raw($select))
                                //             ->where('hotel_id', $key)
                                //             ->where('room_id', $room['id'])
                                //             ->where('date', '<', $start_date)
                                //             ->first()
                                //             ->toArray();
                                $MisData['before'][$room['id']] = 0;
                                if (!empty($BeforeToday['totBook'])) {
                                    $MisData['before'][$room['id']] = $BeforeToday['totBook'];
                                }

                                $AllBookedQry = MasterInventory::select('room_id', DB::raw($select))
                                        ->where('hotel_id', $key)
                                        ->where('room_id', $room['id']);
                                if ($vender_id == 3) {
                                    $AllBookedQry->where('date', '>', $this->ecoStartDate);
                                }
                                $AllBooked = $AllBookedQry->first()->toArray();

                                // $AllBooked = MasterInventory::select('room_id', DB::raw($select))
                                //             ->where('hotel_id', $key)
                                //             ->where('room_id', $room['id'])
                                //             ->first()
                                //             ->toArray();
                                $MisData['allBooked'][$room['id']] = 0;
                                if (!empty($AllBooked['totBook'])) {
                                    $MisData['allBooked'][$room['id']] = $AllBooked['totBook'];
                                }

                                $AllInitialQry = MasterInventory::select('room_id', DB::raw('SUM(initial_quantity) AS totBook'))
                                        ->where('hotel_id', $key)
                                        ->where('room_id', $room['id']);
                                if ($vender_id == 3) {
                                    $AllInitialQry->where('date', '>', $this->ecoStartDate);
                                }
                                $AllInitial = $AllInitialQry->first()->toArray();

                                // $AllInitial = MasterInventory::select('room_id', DB::raw('SUM(initial_quantity) AS totBook'))
                                //             ->where('hotel_id', $key)
                                //             ->where('room_id', $room['id'])
                                //             ->first()
                                //             ->toArray();
                                $MisData['allInitial'][$room['id']] = 0;
                                if (!empty($AllInitial['totBook'])) {
                                    $MisData['allInitial'][$room['id']] = $AllInitial['totBook'];
                                }

                                $MasterInventoryQry = MasterInventory::where('hotel_id', $key)
                                            ->where('room_id', $room['id'])
                                            ->where('date', '>=', $start_date);
                                if ($vender_id == 3) {
                                    $MasterInventoryQry->where('date', '>', $this->ecoStartDate);
                                }
                                $MasterInventory = $MasterInventoryQry->orderBy('date', 'ASC')->get();

                                // $MasterInventory = MasterInventory::where('hotel_id', $key)
                                //                 ->where('room_id', $room['id'])
                                //                 ->where('date', '>=', $start_date)
                                //                 ->orderBy('date', 'ASC')
                                //                 ->get();

                                foreach ($MasterInventory as $booked) {
                                    $total_booked = 0;
                                    if ($bookFrom == 'online') {
                                        $total_booked = $booked->total_booked + $booked->total_blocked - $booked->total_mmt_booking;
                                    } elseif ($bookFrom == 'mmt') {
                                        $total_booked = $booked->total_mmt_booking + $booked->total_blocked;
                                    } elseif ($bookFrom == 'all') {
                                        $total_booked = $booked->total_booked + $booked->total_blocked;
                                    }
                                    $roomData[$booked->date][$room['id']] = $total_booked;
                                }
                            }
                        }
                        $MisData['data'] = $roomData;
                    }
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = count($MisData['rooms']) + 2;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'Booking status of '. $MisData['name'] .' as on ('. date("d-m-Y h:i a") .')');
                    $sheet->mergeCells('A2:A3');
                    $sheet->setCellValueByColumnAndRow(1,2,'Tent Capacity');
                    $sheet->setCellValueByColumnAndRow(1,4,'Up to '. date("d.m.Y", strtotime($start_date .' -1 days')));
                    $j = 1;
                    $total = 0;
                    foreach($MisData['rooms'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,2,$keys);
                        $sheet->setCellValueByColumnAndRow($j,3,$x_value);
                        $total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,2,'Total');
                    $sheet->setCellValueByColumnAndRow($total_column,3,$total);
                    $j = 1;
                    $total = 0;
                    foreach($MisData['before'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,4,$x_value);
                        $total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,4,$total);

                    $i = 5;
                    foreach($MisData['data'] as $dt_key => $sheets_data){
                        // if (array_sum(array_values($sheets_data)) > 0) {
                            $j = 1;
                            $total = 0;
                            $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                            foreach ($sheets_data as $value) {
                                $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                                $total += $value;
                            }
                            $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                            $i++;
                        // }
                    }
                    $sheet->setCellValueByColumnAndRow(1,$i,'Tent Night Sold');
                    $j = 1;
                    $sold_total = 0;
                    foreach($MisData['allBooked'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                        $sold_total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,$i,$sold_total);
                    $i++;
                    $sheet->setCellValueByColumnAndRow(1,$i,'Tent Night Available');
                    $j = 1;
                    $avail_total = 0;
                    foreach($MisData['allInitial'] as $keys => $x_value) {
                    //     $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                        $avail_total += $x_value;
                    }
                    // $sheet->setCellValueByColumnAndRow($total_column,$i,$avail_total);
                    // $i++;
                    $occ_percent = ($sold_total != 0 && $avail_total != 0) ? round(($sold_total / $avail_total) * 100, 2) : 0;
                    $sheet->mergeCellsByColumnAndRow(1, $i, $total_column, $i);
                    $sheet->setCellValueByColumnAndRow(1,$i,'% of Occupancy '. $occ_percent);

                    $file_name = 'documents/Book_count_with_block_report_'. $MisData['name'] .'_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to export report. Please try again.';
                }
                // // $file = 'documents/Order_' . time() . '.pdf';
                // // $pdfname = public_path($file);
                // // PDF::loadHTML(html_entity_decode($html))->save($pdfname);
                // echo $this->site . $file_name;
                // exit;
                // // return response()->download($csvname)->deleteFileAfterSend(true);
            }
        } elseif ($request->request_type == 'export_hotel_availability_report') {
            if (!(parent::checkWritePrivilege(92))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $HotelId = $request->hotelId;
                $HotelList = MasterHotel::where('id', $HotelId)->pluck('name', 'id')->toArray();
                if (!empty($HotelList)) {
                    $MisHotelData = array();
                    foreach ($HotelList as $hotelId => $hotel_name) {
                        $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();
                        $MisData = $rooms = $roomInitial = array();
                        if (!empty($hotelRooms)) {
                            $roomName = array_column($hotelRooms, 'title');
                            $roomQty = array_column($hotelRooms, 'quantity');
                            $rooms = array_combine($roomName, $roomQty);

                            foreach ($hotelRooms as $value) {
                                $roomInitial[$value['id']] = 0;
                                $AllInitial = MasterInventory::select('room_id', DB::raw('SUM(total_available) AS totBook'))
                                            ->where('hotel_id', $hotelId)
                                            ->where('room_id', $value['id'])
                                            ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                                            ->pluck('totBook', 'room_id')
                                            ->toArray();

                                if (!empty($AllInitial) && isset($AllInitial[$value['id']])) {
                                    $roomInitial[$value['id']] = $AllInitial[$value['id']];
                                }
                                $MasterInventory = MasterInventory::where('room_id', $value['id'])
                                    ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                                    ->orderBy('date', 'ASC')
                                    ->get();
                                foreach ($MasterInventory as $data) {
                                    $BlockedHotels = BlockedHotel::where('hotel_id', $hotelId)
                                                    ->where('block_date', date("y-m-d", strtotime($data->date)))
                                                    ->WhereRaw("find_in_set('" . $value['id'] . "',rooms)")
                                                    ->get()->toArray();
                                    if (!empty($BlockedHotels)) {
                                        $MisData[$data->date][$value['title']] = array('initial' => $data->initial_quantity, 'available' => 0, 'booked' => $data->total_booked);
                                    }
                                    else {
                                        $MisData[$data->date][$value['title']] = array('initial' => $data->initial_quantity, 'available' => $data->total_available, 'booked' => $data->total_booked);
                                    }
                                }
                            }
                        }
                        $MisHotelData = array('name' => $hotel_name, 'data' => $MisData, 'rooms' => $rooms, 'total' => $roomInitial);
                    }
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = count($MisHotelData['rooms']) + 2;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'Availability status of '. $MisHotelData['name'] .' as on ('. date("d-m-Y h:i a") .')');
                    $sheet->mergeCells('A2:A3');
                    $sheet->setCellValueByColumnAndRow(1,2,'Tent Capacity');
                    $j = 1;
                    $total = 0;
                    foreach($MisHotelData['rooms'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,2,$keys);
                        $sheet->setCellValueByColumnAndRow($j,3,$x_value);
                        $total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,2,'Total');
                    $sheet->setCellValueByColumnAndRow($total_column,3,$total);
                    $i = 4;
                    foreach($MisHotelData['data'] as $dt_key => $sheets_data){
                        $j = 1;
                        $total = 0;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value['available']);
                            $total += $value['available'];
                        }
                        $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                        $i++;
                    }
                    $sheet->setCellValueByColumnAndRow(1,$i,'Total Available');
                    $j = 1;
                    $sold_total = 0;
                    foreach($MisHotelData['total'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                        $sold_total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,$i,$sold_total);

                    $file_name = 'documents/Availability_report_'. $MisHotelData['name'] .'_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to export report. Please try again.';
                }
            }
        } elseif ($request->request_type == 'export_hotel_availability_with_block_report') {
            if (!(parent::checkWritePrivilege(92))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $HotelId = $request->hotelId;
                $HotelList = MasterHotel::where('id', $HotelId)->pluck('name', 'id')->toArray();
                if (!empty($HotelList)) {
                    $MisHotelData = array();
                    foreach ($HotelList as $hotelId => $hotel_name) {
                        $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();
                        $MisData = $rooms = $roomInitial = array();
                        if (!empty($hotelRooms)) {
                            $roomName = array_column($hotelRooms, 'title');
                            $roomQty = array_column($hotelRooms, 'quantity');
                            $rooms = array_combine($roomName, $roomQty);

                            foreach ($hotelRooms as $value) {
                                $roomInitial[$value['id']] = 0;
                                $AllInitial = MasterInventory::select('room_id', DB::raw('(SUM(total_available) + SUM(total_blocked)) AS totBook'))
                                            ->where('hotel_id', $hotelId)
                                            ->where('room_id', $value['id'])
                                            ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                                            ->pluck('totBook', 'room_id')
                                            ->toArray();

                                if (!empty($AllInitial) && isset($AllInitial[$value['id']])) {
                                    $roomInitial[$value['id']] = $AllInitial[$value['id']];
                                }
                                $MasterInventory = MasterInventory::where('room_id', $value['id'])
                                    ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                                    ->orderBy('date', 'ASC')
                                    ->get();
                                foreach ($MasterInventory as $data) {
                                    // $BlockedHotels = BlockedHotel::where('hotel_id', $hotelId)
                                    //                 ->where('block_date', date("y-m-d", strtotime($data->date)))
                                    //                 ->WhereRaw("find_in_set('" . $value['id'] . "',rooms)")
                                    //                 ->get()->toArray();
                                    // if (!empty($BlockedHotels)) {
                                    //     $MisData[$data->date][$value['title']] = array('initial' => $data->initial_quantity, 'available' => 0, 'booked' => $data->total_booked);
                                    // }
                                    // else {
                                        $MisData[$data->date][$value['title']] = array('initial' => $data->initial_quantity, 'available' => $data->total_available + $data->total_blocked, 'booked' => $data->total_booked);
                                    // }
                                }
                            }
                        }
                        $MisHotelData = array('name' => $hotel_name, 'data' => $MisData, 'rooms' => $rooms, 'total' => $roomInitial);
                    }
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = count($MisHotelData['rooms']) + 2;

                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'Availability status of '. $MisHotelData['name'] .' as on ('. date("d-m-Y h:i a") .')');
                    $sheet->mergeCells('A2:A3');
                    $sheet->setCellValueByColumnAndRow(1,2,'Tent Capacity');
                    $j = 1;
                    $total = 0;
                    foreach($MisHotelData['rooms'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,2,$keys);
                        $sheet->setCellValueByColumnAndRow($j,3,$x_value);
                        $total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,2,'Total');
                    $sheet->setCellValueByColumnAndRow($total_column,3,$total);
                    $i = 4;
                    foreach($MisHotelData['data'] as $dt_key => $sheets_data){
                        $j = 1;
                        $total = 0;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value['available']);
                            $total += $value['available'];
                        }
                        $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                        $i++;
                    }
                    $sheet->setCellValueByColumnAndRow(1,$i,'Total Available');
                    $j = 1;
                    $sold_total = 0;
                    foreach($MisHotelData['total'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                        $sold_total += $x_value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,$i,$sold_total);

                    $file_name = 'documents/Availability_with_block_report_'. $MisHotelData['name'] .'_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to export report. Please try again.';
                }
            }
        } elseif ($request->request_type == 'export_all_hotel_availability') {
            if (!(parent::checkWritePrivilege(92))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $check_date = explode(' - ', $request->filter_date);
                $start_date = date("Y-m-d", strtotime($check_date[0]));
                $end_date = date("Y-m-d", strtotime($check_date[1]));
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                $vender_id = 0;
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();
                if (!empty($MasterHotel)) {
                    $MisHotelData = array();
                    foreach ($MasterHotel as $hotelId => $hotel_name) {
                        $MisHotelData['hotels'][] = $hotel_name;
                        $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->pluck('quantity','id')->toArray();
                        $MisData = $rooms = $roomInitial = array();
                        if (!empty($hotelRooms)) {
                            $capacity = array_sum(array_values($hotelRooms));
                            $MisHotelData['capacity'][] = $capacity;

                            foreach ($hotelRooms as $roomId => $value) {
                                $MasterInventory = MasterInventory::where('room_id', $roomId)
                                    ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                                    ->orderBy('date', 'ASC')
                                    ->get();
                                foreach ($MasterInventory as $data) {
                                    $BlockedHotels = BlockedHotel::where('hotel_id', $hotelId)
                                                    ->where('block_date', date("y-m-d", strtotime($data->date)))
                                                    ->WhereRaw("find_in_set('" . $roomId . "',rooms)")
                                                    ->get()->toArray();
                                    if (empty($BlockedHotels)) {
                                        $MisData[$data->date] = isset($MisData[$data->date]) ? $MisData[$data->date] + $data->total_available : $data->total_available;
                                    } else {
                                        $MisData[$data->date] = isset($MisData[$data->date]) ? $MisData[$data->date] + 0 : 0;
                                    }
                                }
                            }
                        }
                        foreach($MisData as $date => $qty) {
                            $MisHotelData['data'][$date][] = $qty;
                        }
                        // $MisHotelData[] = array('name' => $hotel_name, 'data' => $MisData, 'rooms' => $rooms, 'total' => $roomInitial);
                    }
                    $MisHotelData['hotel_qty'] = array_combine($MisHotelData['hotels'], $MisHotelData['capacity']);
                    // print_r($MisHotelData);exit;
                    $spreadsheet = new Spreadsheet();
                    $sheet = $spreadsheet->getActiveSheet();
                    $total_column = count($MisHotelData['hotels']) + 1;
                    $Props = ($vender_id == 3) ? 'Eco Retreats' : 'Hotels';
                    $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                    $sheet->setCellValueByColumnAndRow(1,1,'Availability status of '. $Props .' as on ('. date("d-m-Y h:i a") .')');
                    $sheet->mergeCells('A2:A3');
                    $sheet->setCellValueByColumnAndRow(1,2,'Tent Capacity');
                    $j = 1;
                    foreach($MisHotelData['hotel_qty'] as $keys => $x_value) {
                        $sheet->setCellValueByColumnAndRow(++$j,2,$keys);
                        $sheet->setCellValueByColumnAndRow($j,3,$x_value);
                    }
                    $i = 4;
                    foreach($MisHotelData['data'] as $dt_key => $sheets_data){
                        $j = 1;
                        $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                        foreach ($sheets_data as $value) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                        }
                        $i++;
                    }

                    $file_name = 'documents/Availability_status_of_'. $Props .'_'. date("d-m-Y h-i-s") .'.xlsx';
                    $xsl_name = public_path($file_name);

                    $writer = new Xlsx($spreadsheet);
                    $writer->save($xsl_name);

                    $responce['status'] = 1;
                    $responce['file_path'] = $this->site . $file_name;
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to export report. Please try again.';
                }
            }
        } elseif ($request->request_type == 'export_hotel_gst_report') {
            if (!(parent::checkWritePrivilege(97))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $vender_id = 0;
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();
                $hotelList = array();
                $start_date = date("Y-m-d", strtotime($request->startDate));
                $end_date = date("Y-m-d", strtotime($request->endDate));
                $date_type = 'OD.'. $request->report_type;
                $gst_percent = $request->gst_percent;
                if ($request->hotel_id != 0) {
                    $hotelList[$request->hotel_id] = $MasterHotel[$request->hotel_id];
                } else {
                    $hotelList = $MasterHotel;
                }
                $MisData = array();
                $GSTDataQuery = DB::table('order_details AS OD')
                            ->join('order_masters AS OM', 'OD.order_master_id', '=', 'OM.id')
                            ->select('OM.invoice_id', 'OM.invoice_serial', 'OM.gst_regd_no', 'OD.service_name', 'OD.service_item_name', 'OD.start_date', 'OD.end_date', 'OM.created_at', DB::raw('(OD.unit_total_price - OD.coupon_amount) AS sub_toal') , 'OD.tax_percentage', 'OD.tax_amount', 'OD.total_room_price')
                            ->where(['OD.service_type' => 'hotel',  'OM.status' => 'completed', 'OM.payment_status' => 'success'])
                            ->whereIn('OD.service_name_id', array_keys($hotelList))
                            ->whereBetween($date_type, [$start_date .' 00:00:00', $end_date .' 23:59:59']);
                if ($vender_id != 0) {
                    $GSTDataQuery->where('OM.vendor_id', $vender_id);
                }
                if ($gst_percent != '0') {
                    $GSTDataQuery->where('OD.tax_percentage', $gst_percent);
                }
                $MisData = $GSTDataQuery->get()->toArray();

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();

                $sheet->setCellValueByColumnAndRow(1,1,'Booking Id');
                $sheet->setCellValueByColumnAndRow(2,1,'Invoice Slno');
                $sheet->setCellValueByColumnAndRow(3,1,'Book Date');
                $sheet->setCellValueByColumnAndRow(4,1,'Customer GST No');
                $sheet->setCellValueByColumnAndRow(5,1,'Hotel Name');
                $sheet->setCellValueByColumnAndRow(6,1,'Room Type');
                $sheet->setCellValueByColumnAndRow(7,1,'Check In');
                $sheet->setCellValueByColumnAndRow(8,1,'Check Out');
                $sheet->setCellValueByColumnAndRow(9,1,'Sub Total Amount');
                $sheet->setCellValueByColumnAndRow(10,1,'GST Percent');
                $sheet->setCellValueByColumnAndRow(11,1,'GST Amount');
                $sheet->setCellValueByColumnAndRow(12,1,'Total Amount');

                $i = 2;
                $total = 0;
                $total_sub = $total_gst = $grand_total = 0;
                foreach($MisData as $val) {
                    $sheet->setCellValueByColumnAndRow(1,$i,$val->invoice_id);
                    $sheet->setCellValueByColumnAndRow(2,$i,$val->invoice_serial);
                    $sheet->setCellValueByColumnAndRow(3,$i,date("d-m-Y h:i a", strtotime($val->created_at)));
                    $sheet->setCellValueByColumnAndRow(4,$i,$val->gst_regd_no);
                    $sheet->setCellValueByColumnAndRow(5,$i,$val->service_name);
                    $sheet->setCellValueByColumnAndRow(6,$i,$val->service_item_name);
                    $sheet->setCellValueByColumnAndRow(7,$i,date("d-m-Y", strtotime($val->start_date)));
                    $sheet->setCellValueByColumnAndRow(8,$i,date("d-m-Y", strtotime($val->end_date)));
                    $sheet->setCellValueByColumnAndRow(9,$i,$val->sub_toal);
                    $sheet->setCellValueByColumnAndRow(10,$i,(int)$val->tax_percentage);
                    $sheet->setCellValueByColumnAndRow(11,$i,$val->tax_amount);
                    $sheet->setCellValueByColumnAndRow(12,$i,$val->total_room_price);
                    $i++;
                    $total_sub += $val->sub_toal;
                    $total_gst += $val->tax_amount;
                    $grand_total += $val->total_room_price;
                }
                $sheet->mergeCellsByColumnAndRow(1, $i, 8, $i);
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $sheet->setCellValueByColumnAndRow(9,$i,$total_sub);
                $sheet->setCellValueByColumnAndRow(11,$i,$total_gst);
                $sheet->setCellValueByColumnAndRow(12,$i,$grand_total);

                $file_name = 'documents/Hotel_GST_report_'. date("d-m-Y", strtotime($start_date)) .' - '. date("d-m-Y", strtotime($end_date)) .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'export_hotel_estimates') {
            $Data = DB::select($request->exportQuery);
            $csv = "documents/hotel_estimates_" . date('d-m-y h-i-a') . ".csv";
            $csvname = public_path($csv);

            $headerArr = array('Estimate ID', 'Hotel Name', 'Room Type', 'Check In', 'Check Out', 'Customer Name', 'Customer Phone', 'Customer Email', 'Total Rooms', 'Adult', 'Child', 'No of Nights', 'Total room Nights', 'Gross Price', 'Discount', 'Sub Total Price', 'CGST', 'SGST', 'Total Price', 'Estimate Date');

            $fp = fopen($csvname, 'w');
            fputcsv($fp, $headerArr);
            if (!empty($Data)) {
                foreach ($Data as $value) {
                    $room_details = json_decode($value->room_details, 1);
                    $rom_html = '';
                    foreach ($room_details as $room) {
                        $rom_html.= $room['quantity'] .' '. $room['room_name'] .',';
                    }
                    $rooms = rtrim($rom_html, ',');
                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $night = ($days == 0) ? 1 : $days;

                    $data['invoice_id'] = $value->invoice_id;
                    $data['service_name'] = $value->service_name;
                    $data['room_type'] = $rooms;
                    $data['start_date'] = $value->start_date;
                    $data['end_date'] = $value->end_date;
                    $data['customer_name'] = $value->customer_name;
                    $data['customer_phone'] = $value->customer_phone;
                    $data['customer_email'] = $value->customer_email;
                    $data['total_rooms'] = $value->total_rooms;
                    $data['total_adults'] = $value->total_adults;
                    $data['total_child'] = $value->total_child;
                    $data['night'] = $night;
                    $data['block_reason'] = $value->total_rooms * $night;
                    $data['total_service_price'] = $value->total_service_price;
                    $data['coupon_amount'] = $value->coupon_amount;
                    $data['sub_total_price'] = $value->sub_total_price;
                    $data['cgst'] = round($value->tax_amount/2, 2);
                    $data['sgst'] = round($value->tax_amount/2, 2);
                    $data['total_order_price'] = $value->total_order_price;
                    $data['created_at'] = $value->created_at;

                    fputcsv($fp, $data);
                }
            }
            fclose($fp);
            return response()->download($csvname)->deleteFileAfterSend(true);
        } elseif ($request->request_type == 'export_room_initial_report') {
            if (!(parent::checkWritePrivilege(72))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $start_date = $request->startDate;
                $end_date = $request->endDate;
                $hotelId = $request->hotel_id;
                $MasterHotel = MasterHotel::find($hotelId);
                $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->pluck('title', 'id')->toArray();
                $MisData = array();
                if (!empty($hotelRooms)) {

                    foreach ($hotelRooms as $key => $value) {
                        $MasterInventory = MasterInventory::where('room_id', $key)
                            ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                            ->orderBy('date', 'ASC')
                            ->get();
                        foreach ($MasterInventory as $data) {
                            $MisData[$data->date][$value] = $data->initial_quantity;
                        }
                    }
                }

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = count($hotelRooms) + 2;

                $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'Initial room status of '. $MasterHotel->name .' as on ('. date("d-m-Y h:i a") .')');
                $sheet->setCellValueByColumnAndRow(1,2,'Date');
                $j = 1;
                foreach($hotelRooms as $value) {
                    $sheet->setCellValueByColumnAndRow(++$j,2,$value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,2,'Total');
                $i = 3;
                foreach($MisData as $kdate => $rdata){
                    $j = 1;
                    $total = 0;
                    $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($kdate)));
                    foreach ($rdata as $value) {
                        $sheet->setCellValueByColumnAndRow(++$j,$i,$value);
                        $total += $value;
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                    $i++;
                }
                $file_name = 'documents/Room_initial_report_'. $MasterHotel->name .'_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        } elseif ($request->request_type == 'modify-block-room-status') {
            if (!(parent::checkWritePrivilege(12))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $BlockedData = HotelAvailability::find($request->Id);
                if (!empty($BlockedData)) {
                    $BlockedData->status = $request->status;
                    $BlockedData->save();

                    $responce['status'] = 1;
                    $responce['message'] = 'Block status modified successfully.';
                } else {
                    $responce['status'] = 0;
                    $responce['message'] = 'Unable to modify status. Plese try again.';
                }
            }
        } elseif ($request->request_type == 'mark_block_booked') {
            if (!(parent::checkWritePrivilege(12))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('hotel_availability')->whereIn('id', $item_array)->update(['status' => 2]);

                $responce['status'] = 1;
                $responce['message'] = 'Block status modified successfully.';
            }
        } elseif ($request->request_type == 'mark_block_released') {
            if (!(parent::checkWritePrivilege(12))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $item_array = json_decode($request->IdArray);
                DB::table('hotel_availability')->whereIn('id', $item_array)->update(['status' => 0]);

                $responce['status'] = 1;
                $responce['message'] = 'Block status modified successfully.';
            }
        } elseif ($request->request_type == 'export_hotel_roomwise_mis_report') {
            if (!(parent::checkWritePrivilege(71))) {
                $responce['status'] = 0;
                $responce['message'] = 'You are not autherised to do this operation.';
            } else {
                $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
                if (Auth::user()->access_type == 'vendor') {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    $MasterHotelQuery->where('vender_id', $vender_id);
                    if ((Auth::user()->role == 3)) {
                        $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                        if (!empty($SubuserAccess)) {
                            $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                        }
                    }
                }
                $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();
                $hotelIds = array_keys($MasterHotel);

                $start_date = date("Y-m-d", strtotime($request->startDate));
                $end_date = date("Y-m-d", strtotime($request->endDate));

                $MisData = array();
                $AllAvailable = $AllBooked = 0;
                foreach ($MasterHotel as $key => $value) {
                    // $HotelRoom = HotelRoom::select(DB::raw('SUM(quantity) AS totRoom'))->where(['hotel_id' => $key, 'status' => 'publish'])->first();
                    // if (!empty($HotelRoom->totRoom)) {
                    //     $MisData['hotels'][$value] = $HotelRoom->totRoom;
                    // } else {
                    //     $MisData['hotels'][$value] = 0;
                    // }
                    $HotelRoom = HotelRoom::where(['hotel_id' => $key, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();  // ->pluck('title', 'id')
                    $roomIds = array_column($HotelRoom, 'id');
                    $roomName = array_column($HotelRoom, 'title');
                    $roomQty = array_column($HotelRoom, 'quantity');
                    array_push($roomName, 'Total');
                    array_push($roomQty, array_sum($roomQty));
                    $MisData['hotels'][$value] = array_combine($roomName, $roomQty);

                    $MasterInventory = MasterInventory::select('date', DB::raw('SUM(total_booked) as totalBook'))
                        ->where('hotel_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->groupBy('date')
                        ->pluck('totalBook', 'date');
                    foreach ($MasterInventory as $dates => $qty) {
                        if (empty($MisData['data'][$dates])) {
                            foreach ($hotelIds as $hids) {
                                $MisData['data'][$dates][$hids] = 0;
                            }
                        }
                        $MisData['data'][$dates][$key] = $qty;
                    }
                    ksort($MisData['data']);
                    if (!isset($MisData['data'])) {
                        $MisData['data'] = [];
                    }
                    $TotalInventory = MasterInventory::select(DB::raw('SUM(total_booked) as totalBook'), DB::raw('SUM(initial_quantity) as totalAvailable'))
                        ->where('hotel_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->first();
                    if (!empty($TotalInventory)) {
                        $MisData['totBooked'][$key] = !is_null($TotalInventory->totalBook) ? $TotalInventory->totalBook : 0;
                        $MisData['totAvailable'][$key] = !is_null($TotalInventory->totalAvailable) ? $TotalInventory->totalAvailable : 0;
                        $MisData['occupancy'][$key] = ($TotalInventory->totalBook != 0 && $TotalInventory->totalAvailable != 0) ? round(($TotalInventory->totalBook / $TotalInventory->totalAvailable) * 100, 2) : 0;
                    } else {
                        $MisData['totBooked'][$key] = 0;
                        $MisData['totAvailable'][$key] = 0;
                        $MisData['occupancy'][$key] = 0;
                    }
                    $AllAvailable += $MisData['totAvailable'][$key];
                    $AllBooked += $MisData['totBooked'][$key];
                }
                // print_r($MisData);exit;
                foreach($MisData['data'] as $date => $date_data) {
                    foreach($date_data as $hid => $val) {
                        $Rooms = HotelRoom::where(['hotel_id' => $hid, 'status' => 'publish'])->orderBy('price', 'desc')->pluck('quantity', 'id')->toArray();
                        $InvData = DB::table('master_inventory AS MI')
                                ->join('hotel_rooms AS HR', 'MI.room_id', '=', 'HR.id')
                                ->where('MI.date', $date)
                                ->whereIn('MI.room_id', array_keys($Rooms))
                                ->orderBy('HR.price', 'desc')
                                ->pluck('MI.total_booked', 'MI.room_id')
                                ->toArray();
                        if (empty($InvData)) {
                            $InvData = array_map(function ($qty) {
                                return 0;
                            }, $Rooms);
                        }
                        $InvData[$hid.'T'] = $val;
                        $MisData['data'][$date][$hid] = $InvData;
                    }
                }
                $MisData['booked'] = $MisData['occups'] = array();
                foreach($MisData['totBooked'] as $hId => $book_qty) {
                    $Rooms = HotelRoom::where(['hotel_id' => $hId, 'status' => 'publish'])->orderBy('price', 'desc')->pluck('quantity', 'id')->toArray();
                    $bookData = DB::table('master_inventory AS MI')
                            ->join('hotel_rooms AS HR', 'MI.room_id', '=', 'HR.id')
                            ->whereBetween('MI.date', [$start_date, $end_date])
                            ->whereIn('MI.room_id', array_keys($Rooms))
                            ->groupBy('MI.room_id')
                            ->orderBy('HR.price', 'desc')
                            ->pluck(DB::raw('SUM(MI.total_booked) as totBooked'), 'MI.room_id')
                            ->toArray();
                    if (empty($bookData)) {
                        $bookData = array_map(function ($qty) {
                            return 0;
                        }, $Rooms);
                    }
                    $bookData[$hId.'T'] = $book_qty;
                    $MisData['booked']  = array_merge($MisData['booked'], array_values($bookData));

                    $initialData = DB::table('master_inventory AS MI')
                            ->join('hotel_rooms AS HR', 'MI.room_id', '=', 'HR.id')
                            ->whereBetween('MI.date', [$start_date, $end_date])
                            ->whereIn('MI.room_id', array_keys($Rooms))
                            ->groupBy('MI.room_id')
                            ->orderBy('HR.price', 'desc')
                            ->pluck(DB::raw('IFNULL((SUM(MI.total_booked) / SUM(MI.initial_quantity) * 100), 0) as occupancy'), 'MI.room_id')
                            ->toArray();
                    if (empty($initialData)) {
                        $initialData = array_map(function ($qty) {
                            return 0;
                        }, $Rooms);
                    }
                    $initialData[$hId.'T'] = $MisData['occupancy'][$hId];
                    $MisData['occups']  = array_merge($MisData['occups'], array_values($initialData));
                }

                $GrandOccPercent = ($AllAvailable != 0 && $AllBooked != 0) ? round(($AllBooked / $AllAvailable) * 100, 2) : 0;
                $MisData['grandBooked'] = $AllBooked;
                $MisData['grandOcc'] = $GrandOccPercent;

                // print_r($MisData);exit;
                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                $total_column = count($MisData['hotels']) + 2;


                $sheet->mergeCells('A2:A4');
                $sheet->setCellValueByColumnAndRow(1,2,'Available');
                $j = 2;
                $i = 2;
                $total = 0;
                foreach($MisData['hotels'] as $keys => $x_value) {
                    $hlength = count($x_value) - 1;
                    $sheet->mergeCellsByColumnAndRow($j, 2, ($j + $hlength), 2);
                    $sheet->setCellValueByColumnAndRow($j, 2, $keys);
                    foreach ($x_value as $r_name => $r_qty) {
                        $sheet->setCellValueByColumnAndRow($j,3,$r_name);
                        $sheet->setCellValueByColumnAndRow($j,4,$r_qty);
                        if ($r_name == 'Total') {
                            $total += $r_qty;
                        }
                        $j++;
                    }
                }
                $sheet->mergeCellsByColumnAndRow($j, 2, $j , 3);
                $sheet->setCellValueByColumnAndRow($j,2,'Total');
                $sheet->setCellValueByColumnAndRow($j,4,$total);
                $total_column = $j;
                $sheet->mergeCellsByColumnAndRow(1, 1, $total_column, 1);
                $sheet->setCellValueByColumnAndRow(1,1,'Booking status of properties from ('. $start_date .' - '. $end_date .')');
                $i = 5;
                foreach($MisData['data'] as $dt_key => $sheets_data){
                    $j = 1;
                    $total = 0;
                    $sheet->setCellValueByColumnAndRow($j,$i,date("d.m.Y", strtotime($dt_key)));
                    foreach ($sheets_data as $hid => $r_data) {
                        foreach ($r_data as $rid => $val) {
                            $sheet->setCellValueByColumnAndRow(++$j,$i,$val);
                            if (strpos($rid, 'T')) {
                                $total += $val;
                            }
                        }
                    }
                    $sheet->setCellValueByColumnAndRow($total_column,$i,$total);
                    $i++;
                }
                $sheet->setCellValueByColumnAndRow(1,$i,'TOTAL');
                $j = 1;
                foreach($MisData['booked'] as $keys => $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,$i,$MisData['grandBooked']);
                $i++;
                $sheet->setCellValueByColumnAndRow(1,$i,'Occupancy%');
                $j = 1;
                foreach($MisData['occups'] as $keys => $x_value) {
                    $sheet->setCellValueByColumnAndRow(++$j,$i,$x_value);
                }
                $sheet->setCellValueByColumnAndRow($total_column,$i,$MisData['grandOcc']);

                $file_name = 'documents/Daywise_hotel_room_book_report_'. date("d-m-Y h-i-s") .'.xlsx';
                $xsl_name = public_path($file_name);

                $writer = new Xlsx($spreadsheet);
                $writer->save($xsl_name);

                $responce['status'] = 1;
                $responce['file_path'] = $this->site . $file_name;
            }
        }
        echo json_encode($responce);
        exit;
    }

    public function addHotel()
    {
        if (!(parent::checkWritePrivilege(7))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $Vendors = User::where('role', '2')->orderBy('company', 'asc')->pluck('company', 'id');
        $Attributes = ServiceAttribute::where('service', 'hotel')->orderBy('name', 'asc')->pluck('name', 'id');
        $HotelAttributes = array();
        foreach ($Attributes as $key => $value) {
            $AttributeValue = AttributeValue::where('attr_id', $key)->orderBy('name', 'asc')->pluck('name', 'id')->toArray();
            $HotelAttributes[$value] = $AttributeValue; //array_values($AttributeValue);
        }
        $CityDetail = City::where(['state_id' => Auth::user()->state])->orderBy('name', 'asc')->pluck('name', 'id')->toArray();

        $SubUser = array();
        if (Auth::user()->role == 2) {
            $SubUserData = User::where('vendor_id', Auth::user()->id)->Where('access_type', '<>', 'agent')->orderBy('first_name', 'asc')->get();
            if (!empty($SubUserData)) {
                foreach ($SubUserData as $value) {
                    $SubUser[$value->id] = $value->first_name . ' ' . $value->last_name;
                }
            }
        }

        return view('hotels.add-hotel', compact('Vendors', 'HotelAttributes', 'CityDetail', 'SubUser'));
    }

    public function hotelAddRequest(Request $request)
    {
        $validate = Validator::make($request->all(), [
            'vender_id' => 'required',
            'name' => 'required|string|min:3|max:100',
            'content' => 'required|string',
            'feature_image' => 'required|mimes:jpeg,png,jpg',
            'banner_image' => 'required|mimes:jpeg,png,jpg',
            'images.*' => 'required|mimes:jpeg,png,jpg',
            'address' => 'required|string',
            'real_address' => 'required|string',
            'city' => 'required|string',
            'place' => 'required|string',
            'check_in_time' => 'required|string',
            'check_out_time' => 'required|string',
            'status' => 'required|string',
            'star_rate' => 'required',
            'terms_conditions' => 'required|string',
            'contact_number' => 'required|digits:10',
            'reception_contact' => 'required|digits:10',
            'contact_email' => 'required|email',
            'gst_applicable' => 'required',
            'show_price' => 'required',
            //                    'gst_number' => 'string',
            //                    'gst_legal_name' => 'string',
            'more_nights' => 'nullable|numeric',
            'foreign_visitors' => 'nullable|numeric',
            'weekend_days' => 'nullable|numeric',
            'week_days' => 'nullable|numeric',
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('hotel-add')->withErrors($validate)->withInput();
        } else {
            $UploadDir = 'images/hotels/';
            $gallery_images = array();
            if ($request->hasFile('banner_image')) {
                if ($request->file('banner_image')->isValid()) {
                    $filenameWithExt = str_replace(' ', '-', $request->file('banner_image')->getClientOriginalName());
                    $banner_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->banner_image->extension();
                    $request->banner_image->move(public_path($UploadDir), $banner_image);
                }
            }
            if ($request->hasFile('feature_image')) {
                if ($request->file('feature_image')->isValid()) {
                    $filenameWithExt = str_replace(' ', '-', $request->file('feature_image')->getClientOriginalName());
                    $feature_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->feature_image->extension();
                    $request->feature_image->move(public_path($UploadDir), $feature_image);
                }
            }
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $file) {
                    $filenameWithExt = str_replace(' ', '-', $file->getClientOriginalName());
                    $gallery_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $file->extension();
                    $file->move(public_path($UploadDir), $gallery_image);
                    array_push($gallery_images, $UploadDir . $gallery_image);
                }
            }
            $policy = '';
            if (isset($request->policy)) {
                $data = array();
                foreach ($request->policy as $value) {
                    $data[$value['title']] = $value['content'];
                }
                $policy = json_encode($data);
            }
            $slug = str_replace(' ', '-', trim(strtolower($request->name)));
            $AttributeValues = AttributeValue::pluck('icon', 'id');
            $Property = $request->property;
            $property_slug_array = array();
            foreach ($Property as $key1 => $attribute) {
                foreach ($attribute as $key2 => $terms) {
                    $temp = explode('~', $terms);
                    $Property[$key1][$key2] = array('name' => $temp[1], 'icon' => $AttributeValues[$temp[0]]);
                    $property_slug_array[] = $temp[1];
                }
            }
            $add_email = $arr = explode(",", $request->additional_email);
            $add_email = array_filter($add_email, function ($n) { return !empty(trim($n)); });

            $add_phone = $arr = explode(",", $request->additional_phone);
            $add_phone = array_filter($add_phone, function ($n) { return !empty(trim($n)); });

            $Hotel = new MasterHotel([
                'vender_id' => $request->vender_id,
                'name' => trim($request->name),
                'slug' => $slug,
                'content' => addslashes($request->content),
                'feature_image' => $UploadDir . $feature_image,
                'banner_image' => $UploadDir . $banner_image,
                'city' => $request->city,
                'place' => $request->place,
                'address' => addslashes($request->address),
                'real_address' => addslashes($request->real_address),
                'contact_email' => $request->contact_email,
                'manager_name' => $request->manager_name,
                'contact_number' => $request->contact_number,
                'reception_contact' => $request->reception_contact,
                'additional_email' => implode(",", $add_email),
                'additional_phone' => implode(",", $add_phone),
                'map_lat' => $request->map_lat,
                'map_lng' => $request->map_lng,
                'gallery' => json_encode($gallery_images),
                'video' => $request->video,
                'policy' => (empty($policy)) ? json_encode([]) : $policy,
                'star_rate' => $request->star_rate,
                'check_in_time' => date("h:i a", strtotime($request->check_in_time)),
                'check_out_time' => date("h:i a", strtotime($request->check_out_time)),
                'status' => $request->status,
                'create_user' => Auth::user()->id,
                'property' => json_encode($Property),
                'property_slug' => implode("~", $property_slug_array),
                'service_fee' => 0, // $request->service_fee,
                'terms_conditions' => $request->terms_conditions,
                'gst_applicable' => $request->gst_applicable,
                'show_price' => $request->show_price,
                'gst_number' => $request->gst_number,
                'gst_legal_name' => $request->gst_legal_name,
                //                'paytm_mid' => $request->paytm_mid,
                //                'hdfc_mid' => $request->hdfc_mid
                'more_nights' => !empty($request->more_nights) ? $request->more_nights : 0,
                'foreign_visitors' => !empty($request->foreign_visitors) ? $request->foreign_visitors : 0,
                'weekend_days' => !empty($request->weekend_days) ? $request->weekend_days : 0,
                'week_days' => !empty($request->week_days) ? $request->week_days : 0,
            ]);

            if ($Hotel->save()) {
                $HotelId = $Hotel->id;
                if (Auth::user()->role == 2) {
                    if (!empty($request->sub_user)) {
                        $userAccess = array();
                        foreach ($request->sub_user as $value) {
                            $userAccess[] = array(
                                'user_id' => $value,
                                'service' => 'hotel',
                                'service_id' => $HotelId
                            );
                        }
                        DB::table('subuser_access')->insertOrIgnore($userAccess);
                    }
                }

                Session::flash('success', 'Hotel details added successfully.');
                return Redirect::to('all-hotels');
            } else {
                Session::flash('success', 'Unable to add Hotel');
                return Redirect::to('hotel-add');
            }
        }
    }

    public function editHotel($id = null)
    {
        if (!(parent::checkWritePrivilege(7))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $HotelDetailsQry = MasterHotel::where('id', $id);
        if (Auth::user()->access_type == 'vendor') {
            $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $HotelDetailsQry->where('vender_id', $vendor_id);
        }
        $HotelDetails = $HotelDetailsQry->first();
        if (!empty($HotelDetails)) {
            $HotelDetails->feature_image = $this->site . $HotelDetails->feature_image;
            $HotelDetails->banner_image = $this->site . $HotelDetails->banner_image;
            $HotelDetails->gallery = json_decode($HotelDetails->gallery);
            $property = json_decode($HotelDetails->property, 1);
            $data = array();
            foreach ($property as $key1 => $attribute) {
                foreach ($attribute as $key2 => $terms) {
                    $data[$key1][$key2] = $terms['name'];
                }
            }
            $HotelDetails->property = $data;
            $HotelDetails->policy = json_decode($HotelDetails->policy, 1);
            $gallery = array();
            $count = 1;
            foreach ($HotelDetails->gallery as $value) {
                $gallery[] = ['id' => $count, 'src' => $this->site . $value];
                $count++;
            }
            $gallery = json_encode($gallery);

            $Vendors = User::where('role', '2')->orderBy('company', 'asc')->pluck('company', 'id');
            $Attributes = ServiceAttribute::where('service', 'hotel')->orderBy('name', 'asc')->pluck('name', 'id');
            $HotelAttributes = array();
            foreach ($Attributes as $key => $value) {
                $AttributeValue = AttributeValue::where('attr_id', $key)->orderBy('name', 'asc')->pluck('name', 'id')->toArray();
                $HotelAttributes[$value] = $AttributeValue; // array_values($AttributeValue);
            }
            $CityDetail = City::where(['state_id' => Auth::user()->state])->orderBy('name', 'asc')->pluck('name', 'id')->toArray();

            $SubUser = array();
            if (Auth::user()->role == 2) {
                $SubUserData = User::where('vendor_id', Auth::user()->id)->Where('access_type', '<>', 'agent')->orderBy('first_name', 'asc')->get();
                if (!empty($SubUserData)) {
                    foreach ($SubUserData as $value) {
                        $checked = 0;
                        $SubuserAccess = SubuserAccess::where(['user_id' => $value->id, 'service' => 'hotel', 'service_id' => $id])->first();
                        if (!empty($SubuserAccess)) {
                            $checked = 1;
                        }
                        $SubUser[] = array('id' => $value->id, 'name' => $value->first_name . ' ' . $value->last_name, 'checked' => $checked);
                    }
                }
            }

            return view('hotels.edit-hotel', compact('Vendors', 'HotelAttributes', 'CityDetail', 'HotelDetails', 'gallery', 'SubUser'));
        } else {
            return redirect()->back();
        }
    }

    public function hotelEditRequest(Request $request)
    {

        $validate = Validator::make($request->all(), [
            'vender_id' => 'required',
            'name' => 'required|string|min:3|max:100',
            'content' => 'required|string',
            'feature_image' => 'mimes:jpeg,png,jpg',
            'banner_image' => 'mimes:jpeg,png,jpg',
            'images.*' => 'mimes:jpeg,png,jpg',
            'address' => 'required|string',
            'real_address' => 'required|string',
            'city' => 'required|string',
            'place' => 'required|string',
            'check_in_time' => 'required|string',
            'check_out_time' => 'required|string',
            'status' => 'required|string',
            'star_rate' => 'required',
            'terms_conditions' => 'required|string',
            'contact_number' => 'required|digits:10',
            'reception_contact' => 'required|string',
            'contact_email' => 'required',
            'gst_applicable' => 'required',
            'show_price' => 'required',
            'more_nights' => 'nullable|numeric',
            'foreign_visitors' => 'nullable|numeric',
            'weekend_days' => 'nullable|numeric',
            'week_days' => 'nullable|numeric',

            //                    'gst_number' => 'string',
            //                    'gst_legal_name' => 'string',
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('hotel-edit/' . $request->id)->withErrors($validate)->withInput();
        } else {
            $add_email = $arr = explode(",", $request->additional_email);
            $add_email = array_filter($add_email, function ($n) { return !empty(trim($n)); });

            $add_phone = $arr = explode(",", $request->additional_phone);
            $add_phone = array_filter($add_phone, function ($n) { return !empty(trim($n)); });

            $slug = str_replace(' ', '-', trim(strtolower($request->name)));
            $Hotel = MasterHotel::find($request->id);
            $Hotel->vender_id = $request->vender_id;
            $Hotel->name = trim($request->name);
            $Hotel->slug = $slug;
            $Hotel->content = addslashes($request->content);
            $Hotel->city = $request->city;
            $Hotel->place = $request->place;
            $Hotel->address = addslashes($request->address);
            $Hotel->real_address = addslashes($request->real_address);
            $Hotel->contact_email = $request->contact_email;
            $Hotel->manager_name = $request->manager_name;
            $Hotel->contact_number = $request->contact_number;
            $Hotel->reception_contact = $request->reception_contact;
            $Hotel->additional_email = implode(',', $add_email);
            $Hotel->additional_phone = implode(',', $add_phone);
            $Hotel->map_lat = $request->map_lat;
            $Hotel->map_lng = $request->map_lng;
            $Hotel->video = $request->video;
            $Hotel->star_rate = $request->star_rate;
            $Hotel->check_in_time = date("h:i a", strtotime($request->check_in_time));
            $Hotel->check_out_time = date("h:i a", strtotime($request->check_out_time));
            $Hotel->status = $request->status;
            $Hotel->service_fee = 0; // $request->service_fee;
            $Hotel->terms_conditions = $request->terms_conditions;
            $Hotel->update_user = Auth::user()->id;
            $Hotel->gst_applicable = $request->gst_applicable;
            $Hotel->show_price = $request->show_price;
            $Hotel->gst_number = $request->gst_number;
            $Hotel->gst_legal_name = $request->gst_legal_name;
            $Hotel->more_nights = !empty($request->more_nights) ? $request->more_nights : 0;
            $Hotel->foreign_visitors = !empty($request->foreign_visitors) ? $request->foreign_visitors : 0;
            $Hotel->weekend_days = !empty($request->weekend_days) ? $request->weekend_days : 0;
            $Hotel->week_days = !empty($request->week_days) ? $request->week_days : 0;
            //            $Hotel->paytm_mid = $request->paytm_mid;
            //            $Hotel->hdfc_mid = $request->hdfc_mid;

            $UploadDir = 'images/hotels/';
            $gallery_images = array();
            if ($request->hasFile('banner_image')) {
                if ($request->file('banner_image')->isValid()) {
                    $old_banner = public_path($Hotel->banner_image);
                    if (file_exists($old_banner)) {
                        unlink($old_banner);
                    }
                    $filenameWithExt = str_replace(' ', '-', $request->file('banner_image')->getClientOriginalName());
                    $banner_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->banner_image->extension();
                    $request->banner_image->move(public_path($UploadDir), $banner_image);
                    $Hotel->banner_image = $UploadDir . $banner_image;
                }
            }
            if ($request->hasFile('feature_image')) {
                if ($request->file('feature_image')->isValid()) {
                    $old_feature = public_path($Hotel->feature_image);
                    if (file_exists($old_feature)) {
                        unlink($old_feature);
                    }
                    $filenameWithExt = str_replace(' ', '-', $request->file('feature_image')->getClientOriginalName());
                    $feature_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->feature_image->extension();
                    $request->feature_image->move(public_path($UploadDir), $feature_image);
                    $Hotel->feature_image = $UploadDir . $feature_image;
                }
            }
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $file) {
                    $filenameWithExt = str_replace(' ', '-', $file->getClientOriginalName());
                    $gallery_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $file->extension();
                    $file->move(public_path($UploadDir), $gallery_image);
                    array_push($gallery_images, $UploadDir . $gallery_image);
                }
            }
            $old_gallery = !empty($Hotel->gallery) ? json_decode($Hotel->gallery) : [];
            $preload_data = ($request->oldimage) ? $request->oldimage : [];
            if (count($preload_data) != count($old_gallery)) {
                $temp = 1;
                foreach ($old_gallery as $key => $value) {
                    if (!in_array($temp, $preload_data)) {
                        if (file_exists(public_path($value))) {
                            unlink(public_path($value));
                            unset($old_gallery[$key]);
                        }
                    }
                    $temp++;
                }
            }
            $gallery_images = array_merge($old_gallery, $gallery_images);
            $Hotel->gallery = json_encode($gallery_images);

            $policy = '';
            if (isset($request->policy)) {
                $data = array();
                foreach ($request->policy as $value) {
                    $data[$value['title']] = $value['content'];
                }
                $policy = json_encode($data);
            }
            $Hotel->policy = (empty($policy)) ? json_encode([]) : $policy;

            $AttributeValues = AttributeValue::pluck('icon', 'id');
            $Property = $request->property;
            $property_slug_array = array();
            foreach ($Property as $key1 => $attribute) {
                foreach ($attribute as $key2 => $terms) {
                    $temp = explode('~', $terms);
                    $Property[$key1][$key2] = array('name' => $temp[1], 'icon' => $AttributeValues[$temp[0]]);
                    $property_slug_array[] = $temp[1];
                }
            }
            $Hotel->property_slug = implode("~", $property_slug_array);
            $Hotel->property = json_encode($Property);

            if ($Hotel->save()) {
                if (Auth::user()->role == 2) {
                    DB::table('subuser_access')->where(['service' => 'hotel', 'service_id' => $Hotel->id])->delete();
                    if (!empty($request->sub_user)) {
                        $userAccess = array();
                        foreach ($request->sub_user as $value) {
                            $userAccess[] = array(
                                'user_id' => $value,
                                'service' => 'hotel',
                                'service_id' => $Hotel->id
                            );
                        }
                        DB::table('subuser_access')->insertOrIgnore($userAccess);
                    }
                }

                Session::flash('success', 'Hotel details updated successfully.');
                return Redirect::to('all-hotels');
            } else {
                Session::flash('success', 'Unable to update Hotel details!');
                return Redirect::to('hotel-edit/' . $request->id);
            }
        }
    }

    public function manageHotelRoom($id = null)
    {
        if (!(parent::checkViewPrivilege(7))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $HotelDetailsQry = MasterHotel::where('id', $id);
        if (Auth::user()->access_type == 'vendor') {
            $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $HotelDetailsQry->where('vender_id', $vendor_id);
        }
        $MasterHotel = $HotelDetailsQry->first();
        if (!empty($MasterHotel)) {
            $HotelRooms = HotelRoom::where('hotel_id', $id)->orderBy('price', 'DESC')->get();

            $Attributes = RoomAttribute::where('vendor_id', $MasterHotel->vender_id)->orderBy('name', 'asc')->pluck('name', 'id');
            $RoomAttributes = array();
            foreach ($Attributes as $key => $value) {
                $AttributeValue = RoomAttributeValue::where('attr_id', $key)->orderBy('name', 'asc')->pluck('name', 'id')->toArray();
                $RoomAttributes[$value] = $AttributeValue;
            }
            return view('hotels.manage-rooms', compact('MasterHotel', 'HotelRooms', 'RoomAttributes'));
        } else {
            return redirect()->back();
        }
    }

    public function roomAddRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(7))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $validate = Validator::make($request->all(), [
            'hotel_id' => 'required',
            'title' => 'required|string|min:2|max:100',
            'image' => 'required|mimes:jpeg,png,jpg',
            'images.*' => 'mimes:jpeg,png,jpg',
            'price' => 'required|regex:/^\s*-?[1-9]\d*(\.\d{1,2})?\s*$/',
            'quantity' => 'required|numeric',
            // 'mmt_quantity' => 'required|numeric',
            'beds' => 'required|numeric',
            'size' => 'numeric',
            'adults' => 'required|numeric',
            'children' => 'numeric',
            'status' => 'required|string',
            'extra_bed_price' => 'required|numeric',
            'extra_bed_allowed' => 'required|numeric'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('manage-hotel-rooms/' . $request->hotel_id)->withErrors($validate)->withInput();
        } else {
            $UploadDir = 'images/hotels/rooms/';
            $gallery_images = array();
            if ($request->hasFile('image')) {
                if ($request->file('image')->isValid()) {
                    $filenameWithExt = str_replace(' ', '-', $request->file('image')->getClientOriginalName());
                    $image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->image->extension();
                    $request->image->move(public_path($UploadDir), $image);
                }
            }
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $file) {
                    $filenameWithExt = str_replace(' ', '-', $file->getClientOriginalName());
                    $gallery_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $file->extension();
                    $file->move(public_path($UploadDir), $gallery_image);
                    array_push($gallery_images, $UploadDir . $gallery_image);
                }
            }
            $Property = $request->property;
            $newProp = array();
            if (!empty($Property)) {
                foreach ($Property as $key1 => $attribute) {
                    $property_slug_array = array();
                    foreach ($attribute as $key2 => $terms) {
                        $temp = explode('~', $terms);
                        $property_slug_array[] = $temp[1];
                    }
                    $newProp[] = array(
                        'name' => $key1,
                        'props' => $property_slug_array
                    );
                }
            }

            $HotelRoom = new HotelRoom([
                'hotel_id' => $request->hotel_id,
                'title' => $request->title,
                'content' => addslashes($request->content),
                'image' => $UploadDir . $image,
                'gallery' => json_encode($gallery_images),
                'price' => $request->price,
                'extra_bed_price' => $request->extra_bed_price,
                'extra_bed_allowed' => $request->extra_bed_allowed,
                'quantity' => $request->quantity,
                // 'mmt_quantity' => $request->mmt_quantity,
                'beds' => $request->beds,
                'size' => $request->size,
                'adults' => $request->adults,
                'children' => $request->children,
                'status' => $request->status,
                'create_user' => Auth::user()->id,
                'property' => json_encode($newProp),
                'bed_type' => $request->bed_type
            ]);
            if ($HotelRoom->save()) {
                // $RoomId = $HotelRoom->id;
                // $MasterHotel = MasterHotel::find($request->hotel_id);
                // $date = date("Y-m-d");
                // $inventory = array();
                // for ($i = 0; $i < 120; $i++) {
                //     $date1 = date("Y-m-d", strtotime($date . ' + ' . $i . ' days'));
                //     $inventory[$i] = [
                //         'vendor_id' => $MasterHotel->vender_id,
                //         'hotel_id' => $request->hotel_id,
                //         'room_id' => $RoomId,
                //         'date' => $date1,
                //         'initial_quantity' => $request->quantity,
                //         'total_available' => $request->quantity,
                //         'total_booked' => 0,
                //         'total_blocked' => 0,
                //         'total_online_completed' => 0,
                //         'total_online_pending' => 0,
                //         'total_offline_completed' => 0,
                //         'total_offline_pending' => 0,
                //         'total_tour_booking' => 0
                //     ];
                // }
                // $MasterInventory = MasterInventory::insert($inventory);

                Session::flash('success', 'Room added successful.');
                return Redirect::to('manage-hotel-rooms/' . $request->hotel_id);
            } else {
                Session::flash('success', 'Unable to add room');
                return Redirect::to('manage-hotel-rooms/' . $request->hotel_id);
            }
        }
    }

    public function editRoom($id = null)
    {
        if (!(parent::checkWritePrivilege(7))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $RoomDetails = HotelRoom::find($id);
        if (!empty($RoomDetails)) {
            $HotelDetailsQry = MasterHotel::where('id', $RoomDetails->hotel_id);
            if (Auth::user()->access_type == 'vendor') {
                $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                $HotelDetailsQry->where('vender_id', $vendor_id);
            }
            $MasterHotel = $HotelDetailsQry->first();
            if (empty($MasterHotel)) {
                return redirect()->back();
            }
            $RoomDetails->image = $this->site . $RoomDetails->image;
            $RoomDetails->gallery = json_decode($RoomDetails->gallery);
            $gallery = array();
            $count = 1;
            if (!empty($RoomDetails->gallery)) {
                foreach ($RoomDetails->gallery as $value) {
                    $gallery[] = ['id' => $count, 'src' => $this->site . $value];
                    $count++;
                }
            }
            $RoomDetails->property = !empty($RoomDetails->property) ? json_decode($RoomDetails->property, 1) : [];
            $gallery = json_encode($gallery);
            $Attributes = RoomAttribute::where('vendor_id', $MasterHotel->vender_id)->orderBy('name', 'asc')->pluck('name', 'id');
            $RoomAttributes = array();
            foreach ($Attributes as $key => $value) {
                $AttributeValue = RoomAttributeValue::where('attr_id', $key)->orderBy('name', 'asc')->pluck('name', 'id')->toArray();
                $RoomAttributes[$value] = $AttributeValue;
            }
            $RoomDetails->mmt_quantity = !empty($RoomDetails->mmt_quantity) ? $RoomDetails->mmt_quantity : 0;

            return view('hotels.edit-room', compact('RoomDetails', 'gallery', 'RoomAttributes'));
        } else {
            return redirect()->back();
        }
    }

    public function roomEditRequest(Request $request)
    {
        $validate = Validator::make($request->all(), [
            'title' => 'required|string|min:2|max:100',
            'image' => 'mimes:jpeg,png,jpg',
            'images.*' => 'mimes:jpeg,png,jpg',
            'price' => 'required|regex:/^\s*-?[1-9]\d*(\.\d{1,2})?\s*$/',
            'quantity' => 'required|numeric',
            'beds' => 'required|numeric',
            'size' => 'numeric',
            'adults' => 'required|numeric',
            'children' => 'numeric',
            'status' => 'required|string',
            'extra_bed_price' => 'required|numeric',
            'extra_bed_allowed' => 'required|numeric'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('room-edit/' . $request->id)->withErrors($validate)->withInput();
        } else {
            $HotelRoom = HotelRoom::find($request->id);
            $master_room_qty = $change_value = 0;
            if ($HotelRoom->quantity < $request->quantity) {
                $master_room_qty = $request->quantity;
                $change_value = $request->quantity - $HotelRoom->quantity;
            }

            $HotelRoom->title = $request->title;
            $HotelRoom->content = addslashes($request->content);
            $HotelRoom->price = $request->price;
            $HotelRoom->extra_bed_price = $request->extra_bed_price;
            $HotelRoom->extra_bed_allowed = $request->extra_bed_allowed;
            $HotelRoom->quantity = $request->quantity;
            // $HotelRoom->mmt_quantity = $request->mmt_quantity;
            $HotelRoom->beds = $request->beds;
            $HotelRoom->size = $request->size;
            $HotelRoom->adults = $request->adults;
            $HotelRoom->children = $request->children;
            $HotelRoom->status = $request->status;
            $HotelRoom->bed_type = $request->bed_type;
            $HotelRoom->update_user = Auth::user()->id;

            $UploadDir = 'images/hotels/rooms/';
            $gallery_images = array();
            if ($request->hasFile('image')) {
                if ($request->file('image')->isValid()) {
                    $old_image = public_path($HotelRoom->image);
                    if (file_exists($old_image)) {
                        unlink($old_image);
                    }
                    $filenameWithExt = str_replace(' ', '-', $request->file('image')->getClientOriginalName());
                    $image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->image->extension();
                    $request->image->move(public_path($UploadDir), $image);
                    $HotelRoom->image = $UploadDir . $image;
                }
            }
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $file) {
                    $filenameWithExt = str_replace(' ', '-', $file->getClientOriginalName());
                    $gallery_image = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $file->extension();
                    $file->move(public_path($UploadDir), $gallery_image);
                    array_push($gallery_images, $UploadDir . $gallery_image);
                }
            }
            $old_gallery = !empty($HotelRoom->gallery) ? json_decode($HotelRoom->gallery) : [];
            $preload_data = ($request->oldimage) ? $request->oldimage : [];
            if (count($preload_data) != count($old_gallery)) {
                $temp = 1;
                foreach ($old_gallery as $key => $value) {
                    if (!in_array($temp, $preload_data)) {
                        if (file_exists(public_path($value))) {
                            unlink(public_path($value));
                            unset($old_gallery[$key]);
                        }
                    }
                    $temp++;
                }
            }
            $gallery_images = array_merge($old_gallery, $gallery_images);
            $HotelRoom->gallery = json_encode($gallery_images);

            $Property = $request->property;
            $newProp = array();
            if (!empty($Property)) {
                foreach ($Property as $key1 => $attribute) {
                    $property_slug_array = array();
                    foreach ($attribute as $key2 => $terms) {
                        $temp = explode('~', $terms);
                        $property_slug_array[] = $temp[1];
                    }
                    $newProp[] = array(
                        'name' => $key1,
                        'props' => $property_slug_array
                    );
                }
            }
            $HotelRoom->property = json_encode($newProp);

            if ($HotelRoom->save()) {
                //                if ($master_room_qty != 0) {
                //                    DB::table('master_inventory')
                //                            ->where(['room_id' => $HotelRoom->id, 'hotel_id' => $HotelRoom->hotel_id])
                //                            ->where('date', '>=', date('Y-m-d'))
                //                            ->increment('total_available', $change_value, ['initial_quantity' => $master_room_qty]);
                //                }
                Session::flash('success', 'Room details updated successfully.');
                return Redirect::to('manage-hotel-rooms/' . $HotelRoom->hotel_id);
            } else {
                Session::flash('success', 'Unable to update room details!');
                return Redirect::to('room-edit/' . $request->id);
            }
        }
    }

    public function hotelAttribute()
    {
        if (!(parent::checkViewPrivilege(9))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $HotelAttributes = ServiceAttribute::where('service', 'hotel')->get();
        return view('hotels.hotel-attributes', compact('HotelAttributes'));
    }

    public function hotelAttributeAddRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(9))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $validate = Validator::make($request->all(), [
            'name' => 'required|string',
            //                    'status' => 'required|string'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('hotel-attribute')->withErrors($validate)->withInput();
        } else {
            $HotelAttribute = new ServiceAttribute([
                'name' => $request->name,
                'service' => 'hotel',
                //                'status' => $request->status
            ]);
            if ($HotelAttribute->save()) {
                Session::flash('success', 'Hotel attribute added successful.');
                return Redirect::to('hotel-attribute');
            } else {
                Session::flash('success', 'Unable to add attribute');
                return Redirect::to('hotel-attribute');
            }
        }
    }

    public function hotelAttributeTerm($id = null)
    {
        if (!(parent::checkViewPrivilege(9))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $ServiceAttribute = ServiceAttribute::find($id);
        if (!empty($ServiceAttribute)) {
            $AttributeTerms = AttributeValue::where('attr_id', $id)->get();
            $site = $this->site;

            return view('hotels.attribute-terms', compact('ServiceAttribute', 'AttributeTerms', 'site'));
        } else {
            return redirect()->back();
        }
    }

    public function hotelAttributeTermAddRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(9))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $validate = Validator::make($request->all(), [
            'name' => 'required|string',
            //            'status' => 'required|string',
            'attr_id' => 'required|numeric',
            'icon' => 'mimes:jpeg,png,jpg'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('hotel-attribute-terms/' . $request->attr_id)->withErrors($validate)->withInput();
        } else {
            $icon_image = '';
            $UploadDir = 'images/attributes/';
            if ($request->hasFile('icon')) {
                if ($request->file('icon')->isValid()) {
                    $filenameWithExt = str_replace(' ', '-', $request->file('icon')->getClientOriginalName());
                    $icon = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->icon->extension();
                    $request->icon->move(public_path($UploadDir), $icon);
                    $icon_image = $UploadDir . $icon;
                }
            }
            $AttributeTerm = new AttributeValue([
                'name' => $request->name,
                'icon' => $icon_image,
                'attr_id' => $request->attr_id,
                //                'status' => $request->status
            ]);
            if ($AttributeTerm->save()) {
                Session::flash('success', 'Attribute term added successful.');
                return Redirect::to('hotel-attribute-terms/' . $request->attr_id);
            } else {
                Session::flash('success', 'Unable to add attribute term');
                return Redirect::to('hotel-attribute-terms/' . $request->attr_id);
            }
        }
    }

    public function roomAttribute()
    {
        if (!(parent::checkViewPrivilege(80))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $RoomAttributes = array();

        $RoomAttributesQry = RoomAttribute::whereRaw('1=1');
        if (Auth::user()->access_type == 'vendor') {
            $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $RoomAttributes = RoomAttribute::where('vendor_id', $vendor_id)->get();
        } else {
            $RoomAttributes = DB::table('room_attributes')
                ->join('users', 'room_attributes.vendor_id', '=', 'users.id')
                ->select('room_attributes.id', 'room_attributes.name', 'users.company')
                ->get();
        }
        $Vendors = User::where('role', '2')->orderBy('company', 'asc')->pluck('company', 'id');
        return view('hotels.room-attributes', compact('RoomAttributes', 'Vendors'));
    }

    public function roomAttributeAddRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(80))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $validate = Validator::make($request->all(), [
            'name' => 'required|string',
            //                    'status' => 'required|string'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('room-attribute')->withErrors($validate)->withInput();
        } else {
            $RoomAttribute = new RoomAttribute([
                'name' => $request->name,
                'vendor_id' => $request->vendor_id,
            ]);
            if ($RoomAttribute->save()) {
                Session::flash('success', 'Room attribute added successfully.');
                return Redirect::to('room-attribute');
            } else {
                Session::flash('success', 'Unable to add attribute');
                return Redirect::to('room-attribute');
            }
        }
    }

    public function roomAttributeTerm($id = null)
    {
        if (!(parent::checkViewPrivilege(80))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $ServiceAttribute = RoomAttribute::find($id);
        if (!empty($ServiceAttribute)) {
            $AttributeTerms = RoomAttributeValue::where('attr_id', $id)->get();
            return view('hotels.room-attribute-terms', compact('ServiceAttribute', 'AttributeTerms'));
        } else {
            return redirect()->back();
        }
    }

    public function roomAttributeTermAddRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(80))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $validate = Validator::make($request->all(), [
            'name' => 'required|string',
            'attr_id' => 'required|numeric',
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('room-attribute-terms/' . $request->attr_id)->withErrors($validate)->withInput();
        } else {
            //            $icon_image = '';
            //            $UploadDir = 'images/attributes/';
            //            if ($request->hasFile('icon')) {
            //                if ($request->file('icon')->isValid()) {
            //                    $filenameWithExt = $request->file('icon')->getClientOriginalName();
            //                    $icon = pathinfo($filenameWithExt, PATHINFO_FILENAME) . '_' . time() . '.' . $request->icon->extension();
            //                    $request->icon->move(public_path($UploadDir), $icon);
            //                    $icon_image = $UploadDir . $icon;
            //                }
            //            }
            $AttributeTerm = new RoomAttributeValue([
                'name' => $request->name,
                //                'icon' => $icon_image,
                'attr_id' => $request->attr_id,
                //                'status' => $request->status
            ]);
            if ($AttributeTerm->save()) {
                Session::flash('success', 'Attribute term added successfully.');
                return Redirect::to('room-attribute-terms/' . $request->attr_id);
            } else {
                Session::flash('success', 'Unable to add attribute term');
                return Redirect::to('room-attribute-terms/' . $request->attr_id);
            }
        }
    }

    public function hotelPricing()
    {
        if (!(parent::checkViewPrivilege(11))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotel = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id)->pluck('name', 'id');

        return view('hotels.hotel-room-pricing', compact('MasterHotel'));
    }

    public function getHotelPricing(Request $request)
    {

        $aColumns = array('hotel_name', 'room_name', 'price_plan', 'offer_percentage', 'end_date', 'id', 'created_by');
        $sIndexColumn = "id";
        $sTable = "hotel_room_pricing";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY id DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */

        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $sWhere = 'WHERE `vendor_id` = ' . $vender_id;
        if ($vender_id == 3) {
            $sWhere .= ' AND `created_at` > "'. $this->ecoStartDate .'" ';
        }
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $sWhere .= ' AND hotel_id in (' . implode(',', $SubuserAccess) . ')';
            }
        }
        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM $sTable $sWhere GROUP BY price_plan $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();

            $discount_type = ($aRow->offer_type == 'plus') ? '+' : '-';
            $row[] = $aRow->hotel_name;
            $row[] = $aRow->room_name;
            $row[] = $aRow->price_plan;
            $row[] = "(" . $discount_type . ")" . $aRow->offer_percentage;
            $row[] = $aRow->end_date; //date("M d Y", strtotime($aRow->start_date));
            $row[] = '<a href="javascript:void(0)" class="delete-data" data-plan="' . $aRow->price_plan . '">Delete</a>';
            $output['data'][] = $row;
        }

        echo json_encode($output);
        exit;
    }

    public function manageHotelPricing()
    {
        if (!(parent::checkWritePrivilege(11))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');

        return view('hotels.manage-hotel-pricing', compact('MasterHotel'));
    }

    public function addHotelPricing(Request $request)
    {
        $validate = Validator::make($request->all(), [
            'hotel_id' => 'required|numeric',
            'room_id' => 'required|numeric',
            'room_name' => 'required|string',
            'hotel_name' => 'required|string',
            'price_plan' => 'required|string|unique:hotel_room_pricing',
            'offer_percentage' => 'required|numeric',
            'offer_type' => 'required|string',
            'check_date' => 'required|string'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('manage-hotel-pricing')->withErrors($validate)->withInput();
        } else {
            $check_date = explode(' - ', $request->check_date);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));

            $OldPricing = HotelRoomPricing::where('room_id', $request->room_id)
                ->where('start_date', '>=', $start_date)
                ->where('start_date', '<=', $end_date)
                ->get()->toArray();
            if (empty($OldPricing)) {
                $save_status = 0;
                $MasterHotel = MasterHotel::find($request->hotel_id);
                $HotelRoom = HotelRoom::find($request->room_id);
                // if ($start_date != $end_date) {
                    $difference = strtotime($end_date) - strtotime($start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $Pricing_data = array();

                    for ($i = 0; $i <= $days; $i++) {
                        $roomPrice = $HotelRoom->price;
                        $date = date("Y-m-d", strtotime($start_date . ' + ' . $i . ' days'));
                        $Pricing_data[$i] = [
                            'vendor_id' => $MasterHotel->vender_id,
                            'hotel_id' => $request->hotel_id,
                            'hotel_name' => $request->hotel_name,
                            'room_id' => $request->room_id,
                            'room_name' => $request->room_name,
                            'price_plan' => $request->price_plan,
                            'offer_percentage' => $request->offer_percentage,
                            'offer_type' => $request->offer_type,
                            'start_date' => $date,
                            'end_date' => $request->check_date,
                            'created_by' => Auth::user()->id
                        ];
                        $MasterInventory = MasterInventory::where(['room_id' => $request->room_id, 'date' => $date])->first();
                        if ($request->offer_type == 'minus') {
                            $roomPrice -= $request->offer_percentage;
                        } else {
                            $roomPrice += $request->offer_percentage;
                        }
                        $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $date])
                                        ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                        ->first();

                        if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id) && !empty($MasterInventory)) {
                            $DataToSend = '';
                            $InvRateplanData = MmtRatePlans::where(['room_type_code' => $HotelRoom->mmt_room_id, 'is_active' => 'true'])->first();
                            if (!empty($InvRateplanData)) {
                                if ($InvRateplanData->rate_plan_code && $HotelRoom->adults > 0) {

                                    $DataToSend .= '<Rate currencyCode="INR" code="'. $InvRateplanData->rate_plan_code .'" rateType="b2c">
                                                <PerOccupancyRates>';
                                    if ($HotelRoom->adults > 1) {
                                        for ($j = 1; $j <= $HotelRoom->adults; $j++) {
                                            $DataToSend .= '<PerOccupancy occupancy="'. $j .'" rate="'. $roomPrice .'" />';
                                        }
                                    } else if ($HotelRoom->adults == 1) {
                                        $DataToSend .= '<PerOccupancy occupancy="1" rate="' . $roomPrice . '" />';
                                    }
                                    $DataToSend .= '</PerOccupancyRates>';
                                    if ($HotelRoom->extra_bed_allowed > 0 && $HotelRoom->extra_bed_price > 0) {
                                        $DataToSend .= '<AdditionalGuestRates>
                                                            <AdditionalGuestRate type="Adult" rate="' . $HotelRoom->extra_bed_price . '" />
                                                            <AdditionalGuestRate type="Child" ageRange="1" rate="0" />
                                                            <AdditionalGuestRate type="Child" ageRange="2" rate="'. $HotelRoom->extra_bed_price .'" />
                                                            <AdditionalGuestRate type="Child" ageRange="3" rate="'. $HotelRoom->extra_bed_price .'" />
                                                        </AdditionalGuestRates>';
                                    }
                                    $DataToSend .= '</Rate>';
                                }
                            }
                            if (!empty($DataToSend)) {
                                $closed = "false";
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                            ->get()->toArray();
                                if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                    $closed = "true";
                                }
                                $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                            <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                <AvailRateUpdate locatorID="1">
                                                    <DateRange from="'. $date . '" to="' . $date .'"/>
                                                    <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                                    '. $DataToSend .'
                                                </AvailRateUpdate>
                                            </AvailRateUpdateRQ>';
                                DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('add_hotel_pricing', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'rate', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                                DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('add_hotel_pricing', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'rate', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                        }
                        if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id) && !empty($MasterInventory)) {
                            $DataToSend = '';
                            $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                            if (!empty($InvRateplanData)) {
                                $base_plan = $additional_plan = '';
                                if ($HotelRoom->adults > 1) {
                                    for ($j = 1; $j <= $HotelRoom->adults; $j++) {
                                        $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="'. $j .'" AmountBeforeTax="'. $roomPrice .'"/>';
                                    }
                                } else if ($HotelRoom->adults == 1) {
                                    $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="1" AmountBeforeTax="'. $roomPrice .'"/>';
                                }
                                if ($HotelRoom->extra_bed_allowed > 0 && $HotelRoom->extra_bed_price > 0) {
                                    $additional_plan .= '<AdditionalGuestAmounts>
                                                            <AdditionalGuestAmount AgeQualifyingCode="10" Amount="'. $HotelRoom->extra_bed_price .'"/>
                                                            <AdditionalGuestAmount AgeQualifyingCode="8" Amount="'. $HotelRoom->extra_bed_price .'"/>
                                                            <AdditionalGuestAmount AgeQualifyingCode="6" Amount="0"/>
                                                        </AdditionalGuestAmounts>';
                                }
                                $xml = '<OTA_HotelRateAmountNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                            <RateAmountMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                <RateAmountMessage>
                                                    <StatusApplicationControl Start="'. $date .'" End="'. $date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                    <Rates>
                                                        <Rate>
                                                            <BaseByGuestAmts>
                                                                '. $base_plan .'
                                                            </BaseByGuestAmts>
                                                            '. $additional_plan .'
                                                        </Rate>
                                                    </Rates>
                                                </RateAmountMessage>
                                            </RateAmountMessages>
                                        </OTA_HotelRateAmountNotifRQ>';

                                DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('add_hotel_pricing', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $xml ."', '0', '". date('Y-m-d H:i:s') ."', 'rate', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                        }
                    }
                    $save_status = HotelRoomPricing::insert($Pricing_data);
                // } else {
                //     $HotelPricing = new HotelRoomPricing([
                //         'hotel_id' => $request->hotel_id,
                //         'hotel_name' => $request->hotel_name,
                //         'room_id' => $request->room_id,
                //         'room_name' => $request->room_name,
                //         'price_plan' => $request->price_plan,
                //         'offer_percentage' => $request->offer_percentage,
                //         'offer_type' => $request->offer_type,
                //         'start_date' => $start_date,
                //         'end_date' => $request->check_date,
                //         'created_by' => Auth::user()->id
                //     ]);
                //     $save_status = $HotelPricing->save();
                // }
                if ($save_status) {
                    Session::flash('success', 'Hotel Pricing saved successful.');
                    return Redirect::to('hotel-room-pricing');
                } else {
                    Session::flash('success', 'Unable to add pricing.');
                    return Redirect::to('manage-hotel-pricing');
                }
            } else {
                Session::flash('success', 'There is already a pricing present on this date. please change the date and try again!');
                return Redirect::to('manage-hotel-pricing');
            }
        }
    }

    public function hotelRoomBlockData()
    {
        if (!(parent::checkViewPrivilege(12))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id');
        return view('hotels.hotel-room-block-data', compact('MasterHotel'));
    }

    public function getBlockData(Request $request)
    {

        $aColumns = array('id', 'hotel_name', 'room_name', 'quantity', 'block_reason', 'block_date');
        $sIndexColumn = "id";
        $sTable = "hotel_availability";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY id DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $vendor_condtition = ' AND `vendor_id` = '. $vender_id;
        if ($vender_id == 3) {
            $vendor_condtition .= ' AND `created_at` > "'. $this->ecoStartDate .'" ';
        }
        $sWhere = 'WHERE status = 1 '. $vendor_condtition;
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $sWhere .= ' AND hotel_id in (' . implode(',', $SubuserAccess) . ')';
            }
        }
        if (!empty($_POST['searchValue1']) || !empty($_POST['searchValue2']) || !empty($_POST['searchValue3'])) {
            $condition1 = '';
            $condition2 = '';
            $condition3 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                $condition1 .= ' AND hotel_id = "' . $_POST['searchValue1'] . '"';
            }
            if (!empty($_POST['searchValue2'])) {
                $_POST['searchValue2'] = parent::cleanString($_POST['searchValue2']);
                $condition2 .= ' AND room_id = "' . $_POST['searchValue2'] . '"';
            }
            // if (!empty($_POST['searchValue3'])) {
            //     $condition3 .= ' AND block_date = "' . date("Y-m-d", strtotime($_POST['searchValue3'])) . '"';
            // }
            if (!empty($_POST['searchValue3'])) {
                $check_date = explode(' - ', $_POST['searchValue3']);
                $condition3 .= ' AND block_date BETWEEN "' . date("Y-m-d", strtotime($check_date[0])) . '" AND "' . date("Y-m-d", strtotime($check_date[1])) . '"';
            }
            $sWhere .= $condition1 . $condition2 . $condition3;
        }
        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $exQuery = "SELECT * FROM $sTable $sWhere $sOrder";
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM   $sTable $sWhere $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();

            $row[] = '<div class="checkbox-fade fade-in-primary"><label><input type="checkbox" value="' . $aRow->id . '" class="itemcheck"><span class="cr"><i class="cr-icon icofont icofont-ui-check txt-primary"></i></span></label></div>';
            $row[] = $aRow->hotel_name;
            $row[] = $aRow->room_name;
            $row[] = $aRow->quantity;
            $row[] = $aRow->block_reason;
            $row[] = date("d-M-Y", strtotime($aRow->block_date));
            $row[] = '<div class="btn-group">
                <button aria-expanded="false" data-toggle="dropdown" class="btn btn-info btn-xs btn-outline dropdown-toggle waves-effect waves-light" type="button">Action <span class="caret"></span></button>
                <ul role="menu" class="dropdown-menu">
                    <li><a href="javascript:void(0);" class="modify-status" data-id="' . $aRow->id . '" data-status="2">Mark as Booked</a></li>
                    <li><a href="javascript:void(0);" class="modify-status" data-id="' . $aRow->id . '" data-status="0">Mark as Released</a></li>
                </ul>
            </div>';
            //            $row[] = ($aRow->status == '1') ? '<span style="text-transform: capitalize;font-size: 12px;color: #fff;background-color: #717171;font-weight: 700;border-radius: 0.25rem;padding: 0.25em 0.4em;">Blocked</span>' : '<span style="background-color: #28a745;font-size: 12px;font-weight: 700;border-radius: 0.25rem;padding: 0.25em 0.4em;color: #fff;text-transform: capitalize;">Available</span>';

            //            <li><a href="javascript:void(0);" class="change-status" data-id="'. $aRow->id .'" data-status="'. $aRow->status .'">'. $status .'</a></li>
            $output['data'][] = $row;
        }
        $output['exportQuery'] = $exQuery;

        echo json_encode($output);
        exit;
    }

    public function blockHotelRoom()
    {
        if (!(parent::checkWritePrivilege(12))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id')->toArray();
        $hotelHtml = '';
        foreach ($MasterHotel as $key => $value) {
            $hotelHtml .= '<option value="' . $key . '">' . $value . '</option>';
        }
        $Maxdates = DB::table('master_inventory')
                    ->whereIn('hotel_id', array_keys($MasterHotel))
                    ->groupBy('hotel_id')
                    ->pluck(DB::raw('MAX(date) AS date'), 'hotel_id')
                    ->toArray();
        $MaxDateArr = json_encode($Maxdates);

        return view('hotels.block-hotel-room', compact('MasterHotel', 'hotelHtml', 'MaxDateArr'));
    }

    public function blockHotelRoomRequest(Request $request)
    {
        if ($request->block_type == 'single') {
            $validate = Validator::make($request->all(), [
                'hotel_id' => 'required|numeric',
                'room_id' => 'required|numeric',
                'room_name' => 'required|string',
                'hotel_name' => 'required|string',
                'block_date' => 'required|string',
                'block_reason' => 'required|string',
                'quantity' => 'required|numeric|min:1'
            ]);
            if ($validate->fails()) {
                $errors = $validate->errors();
                return Redirect::to('block-hotel-room')->withErrors($validate)->withInput();
            } else {
                $block_date = explode(" - ", $request->block_date);
                $start_date = date("Y-m-d", strtotime($block_date['0']));
                $end_date = date("Y-m-d", strtotime($block_date['1']));
                $OrderData = MasterInventory::where('room_id', $request->room_id)
                    ->whereBetween('date', [$start_date, $end_date])
                    ->get();
                if (!empty($OrderData)) {
                    $MasterHotel = MasterHotel::find($request->hotel_id);
                    if (!empty($MasterHotel)) {
                        $HotelRoom = HotelRoom::find($request->room_id);
                        $status = 0;
                        foreach ($OrderData as $value) {
                            $MasterInventory = MasterInventory::where(['room_id' => $request->room_id, 'date' => $value->date])->first();
                            if (!empty($MasterInventory) && $MasterInventory->total_available > 0) {
                                $block_qty = ($MasterInventory->total_available >= $request->quantity) ? $request->quantity : $MasterInventory->total_available;
                                $MasterInventory->total_available -= $block_qty;
                                $MasterInventory->total_blocked += $block_qty;
                                $MasterInventory->save();

                                $HotelAvailability = new HotelAvailability([
                                    'vendor_id' => $MasterHotel->vender_id,
                                    'hotel_id' => $request->hotel_id,
                                    'hotel_name' => $request->hotel_name,
                                    'room_id' => $request->room_id,
                                    'room_name' => $request->room_name,
                                    'block_date' => $value->date,
                                    'block_reason' => $request->block_reason,
                                    'quantity' => $block_qty,
                                    'created_by' => Auth::user()->id,
                                    'status' => 1
                                ]);
                                if ($HotelAvailability->save()) {
                                    $status = 1;
                                    // parent::updateMmtInventory($MasterHotel->vender_id, $MasterHotel->id);
                                    $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $MasterInventory->date])
                                                    ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                                    ->first();
                                    if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {
                                        $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                    ->where('block_date', $MasterInventory->date)
                                                    ->where('rooms', $MasterInventory->room_id)
                                                    ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                                    ->get()->toArray();
                                        $closed = 'false';
                                        if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                            $closed = "true";
                                        }
                                        $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                                    <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                        <AvailRateUpdate locatorID="1">
                                                            <DateRange from="'. $value->date . '" to="' . $value->date .'"/>
                                                            <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                                        </AvailRateUpdate>
                                                    </AvailRateUpdateRQ>';
                                        DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                                        DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                                    }
                                    if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                                        $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                    ->where('block_date', $MasterInventory->date)
                                                    ->where('rooms', $MasterInventory->room_id)
                                                    ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                                    ->get()->toArray();
                                        $closed = 'Open';
                                        if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                            $closed = "Close";
                                        }
                                        $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                                        if (!empty($InvRateplanData)) {
                                            // Availability
                                            $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                        <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                        <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                            <StatusApplicationControl Start="'. $value->date .'" End="'. $value->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                            <RestrictionStatus Status="'. $closed .'" />
                                                        </AvailStatusMessage>
                                                        </AvailStatusMessages>
                                                    </OTA_HotelAvailNotifRQ>';
                                            DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                                        }
                                    }
                                }
                            }
                        }
                        if ($status == 1) {
                            Session::flash('success', 'Hotel room blocked successful.');
                            return Redirect::to('hotel-room-block-data');
                        } else {
                            Session::flash('success', 'Unable to block room. please try again.');
                            return Redirect::to('block-hotel-room');
                        }
                    } else {
                        Session::flash('success', 'Unable to block room. please try again.');
                        return Redirect::to('block-hotel-room');
                    }
                } else {
                    Session::flash('success', 'Unable to block room.');
                    return Redirect::to('block-hotel-room');
                }
            }
        } elseif ($request->block_type == 'multiple') {
            $hotel = $request->hotel_id;
            $rooms = $request->room_id;
            $check_date = explode(' - ', $request->block_date);
            $block_st_date = date("Y-m-d", strtotime($check_date[0]));
            $block_end_date = date("Y-m-d", strtotime($check_date[1]));
            $BlockedHotels = BlockedHotel::where('hotel_id', $hotel)
                ->whereBetween('block_date', [$block_st_date, $block_end_date])
                ->where(function ($query) use ($rooms) {
                    foreach ($rooms as $value) {
                        $query->orWhereRaw("find_in_set('" . $value . "',rooms)");
                    }
                })
                ->get()->toArray();
            if (empty($BlockedHotels)) {
                $Blocked_data = array();
                $key = 0;
                $MasterHotel = MasterHotel::find($hotel);
                $tmp_date = $block_st_date;
                while ($tmp_date <= $block_end_date) {
                    $Blocked_data[$key] = [
                        'vendor_id' => $MasterHotel->vender_id,
                        'hotel_id' => $hotel,
                        'hotel_name' => $MasterHotel->name,
                        'rooms' => implode(',', $rooms),
                        'block_date' => date("Y-m-d", strtotime($tmp_date)),
                        'block_reason' => $request->block_reason,
                        'created_by' => Auth::user()->id
                    ];
                    foreach ($rooms as $roomId) {
                        $HotelRoom = HotelRoom::find($roomId);
                        $MasterInventory = MasterInventory::where(['room_id' => $roomId, 'date' => date("Y-m-d", strtotime($tmp_date))])->first();
                        if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id) && !empty($MasterInventory)) {
                            $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                        <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                            <AvailRateUpdate locatorID="1">
                                                <DateRange from="'. $tmp_date . '" to="' . $tmp_date .'"/>
                                                <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="true" />
                                            </AvailRateUpdate>
                                        </AvailRateUpdateRQ>';
                            DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                            DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                        }
                        if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id) && !empty($MasterInventory)) {
                            $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                            if (!empty($InvRateplanData)) {
                                // Availability
                                $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                            <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                            <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                <StatusApplicationControl Start="'. $tmp_date .'" End="'. $tmp_date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                <RestrictionStatus Status="Close" />
                                            </AvailStatusMessage>
                                            </AvailStatusMessages>
                                        </OTA_HotelAvailNotifRQ>';
                                DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('full_block_web', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                        }
                    }
                    $key++;
                    $tmp_date = date("Y-m-d", strtotime($tmp_date . ' + 1 day'));
                }
                $save_status = BlockedHotel::insert($Blocked_data);
                if ($save_status) {
                    $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
                    // parent::updateMmtInventory($vender_id);

                    Session::flash('success', 'Hotels blocked successfully.');
                    return Redirect::to('blocked-hotels');
                } else {
                    Session::flash('success', 'Unable to block Hotel.');
                    return Redirect::to('block-hotel-room');
                }
            } else {
                Session::flash('success', 'Selected hotel rooms are already blocked for this date. please change date and try again.');
                return Redirect::to('block-hotel-room');
            }
        } elseif ($request->block_type == 'future') {
            $validate = Validator::make($request->all(), [
                'hotel_id' => 'required|numeric',
                'block_date' => 'required|string',
                'block_reason' => 'required|string',
            ]);
            if ($validate->fails()) {
                $errors = $validate->errors();
                return Redirect::to('block-hotel-room')->withErrors($validate)->withInput();
            } else {
                $check_date = explode(' - ', $request->block_date);
                $block_st_date = date("Y-m-d", strtotime($check_date[0]));
                $block_end_date = date("Y-m-d", strtotime($check_date[1]));
                $roomIds = ($request->room_id);
                sort($roomIds);
                // $request->room_id = sort($request->room_id);
                $room_qty_array = array_combine($roomIds, $request->room_quantity);
                // echo "<pre>";print_r($request->all());print_r($room_qty_array);exit;
                $BlockData = array();
                $MasterHotel = MasterHotel::find($request->hotel_id);
                foreach ($room_qty_array as $key => $value) {
                    $HotelRoom = HotelRoom::find($key);
                    $tmp_date = $block_st_date;
                    while ($tmp_date <= $block_end_date) {
                        $ExistBlock = HotelAvailability::select(DB::raw('SUM(quantity) AS totBlocked'))->where(['room_id' => $key, 'block_date' => $tmp_date])->first();
                        $totBlocked = (!empty($ExistBlock->totBlocked)) ? $ExistBlock->totBlocked : 0;
                        if (($totBlocked + $value) <= $HotelRoom->quantity) {
                            $BlockData[] = array(
                                'vendor_id' => $MasterHotel->vender_id,
                                'hotel_id' => $request->hotel_id,
                                'hotel_name' => $MasterHotel->name,
                                'room_id' => $key,
                                'room_name' => $HotelRoom->title,
                                'block_date' => $tmp_date,
                                'block_reason' => $request->block_reason,
                                'quantity' => $value,
                                'created_by' => Auth::user()->id,
                                'status' => 1
                            );
                            $tmp_date = date("Y-m-d", strtotime($tmp_date . ' + 1 day'));
                        } else {
                            Session::flash('success', 'Sorry, Maximum ' . $HotelRoom->quantity . ' ' . $HotelRoom->title . ' rooms can be blocked. please try again.');
                            return Redirect::to('block-hotel-room');
                        }
                    }
                }
                $save_status = HotelAvailability::insert($BlockData);

                if ($save_status) {
                    // parent::updateMmtInventory($vender_id);

                    Session::flash('success', 'Hotel rooms blocked successfully.');
                    return Redirect::to('hotel-room-block-data');
                } else {
                    Session::flash('success', 'Unable to block Hotel inventory.');
                    return Redirect::to('block-hotel-room');
                }
            }
        }
    }

    public function blockedHotels()
    {
        if (!(parent::checkViewPrivilege(12))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');
        $hotelHtml = '';
        foreach ($MasterHotel as $key => $value) {
            $hotelHtml .= '<option value="' . $key . '">' . $value . '</option>';
        }

        return view('hotels.blocked-hotels', compact('MasterHotel', 'hotelHtml'));
    }

    public function getBlockedHotels(Request $request)
    {

        $aColumns = array('hotel_name', 'rooms', 'block_date', 'block_reason', 'id');
        $sIndexColumn = "id";
        $sTable = "blocked_hotels";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY id DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $sWhere = 'WHERE `vendor_id` = ' . $vender_id;
        if ($vender_id == 3) {
            $sWhere .= ' AND `created_at` > "'. $this->ecoStartDate .'" ';
        }
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $sWhere .= ' AND hotel_id in (' . implode(',', $SubuserAccess) . ')';
            }
        }

        if (!empty($_POST['searchValue1']) || !empty($_POST['searchValue2']) || !empty($_POST['searchValue3'])) {
            $condition1 = '';
            $condition2 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                $condition1 .= ' AND hotel_id = "' . $_POST['searchValue1'] . '"';
            }
            if (!empty($_POST['searchValue2'])) {
                $check_date = explode(' - ', $_POST['searchValue2']);
                $condition2 .= ' AND block_date BETWEEN "' . date("Y-m-d", strtotime($check_date[0])) . '" AND "' . date("Y-m-d", strtotime($check_date[1])) . '"';
            }

            $sWhere .= $condition1 . $condition2;
        }

        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM   $sTable $sWhere $sOrder $sLimit";
        // echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();

            // $UserData = User::find($aRow->created_by);
            $HotelRoom = HotelRoom::whereIn('id', explode(',', $aRow->rooms))->pluck('title')->toArray();

            $row[] = '<div class="checkbox-fade fade-in-primary"><label><input type="checkbox" value="' . $aRow->id . '" class="itemcheck"><span class="cr"><i class="cr-icon icofont icofont-ui-check txt-primary"></i></span></label></div>';
            $row[] = $aRow->hotel_name;
            $row[] = implode(', ', $HotelRoom);
            $row[] = date("M d Y", strtotime($aRow->block_date));
            $row[] = $aRow->block_reason;
            // $row[] = $UserData->first_name . ' ' . $UserData->last_name;
            $row[] = '<div class="btn-group">
                <button aria-expanded="false" data-toggle="dropdown" class="btn btn-info btn-xs btn-outline dropdown-toggle waves-effect waves-light" type="button">Action <span class="caret"></span></button>
                <ul role="menu" class="dropdown-menu">
                    <li><a href="javascript:void(0);" class="delete-data" data-id="' . $aRow->id . '">Delete</a></li>
                </ul>
            </div>';
            //            <li><a href="javascript:void(0);" class="change-status" data-id="'. $aRow->id .'" data-status="'. $aRow->status .'">'. $status .'</a></li>
            $output['data'][] = $row;
        }

        echo json_encode($output);
        exit;
    }

    public function hotelSales()
    {
        if (!(parent::checkViewPrivilege(13))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        return view('hotels.hotel-sales');
    }

    public function getHotelsales(Request $request)
    {

        $aColumns = array('hotel_name', 'start_date', 'end_date', 'created_by', 'id');
        $sIndexColumn = "id";
        $sTable = "hotel_sales";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY id DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $sWhere = 'WHERE `vendor_id` = ' . $vender_id;
        if ($vender_id == 3) {
            $sWhere .= ' AND `created_at` > "'. $this->ecoStartDate .'" ';
        }
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $sWhere .= ' AND hotel_id in (' . implode(',', $SubuserAccess) . ')';
            }
        }
        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM   $sTable $sWhere $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();

            $row[] = '<div class="checkbox-fade fade-in-primary"><label><input type="checkbox" value="' . $aRow->id . '" class="itemcheck"><span class="cr"><i class="cr-icon icofont icofont-ui-check txt-primary"></i></span></label></div>';
            $row[] = $aRow->hotel_name;
            // $row[] = $aRow->room_name;
            $row[] = date("M d Y", strtotime($aRow->start_date));
            $row[] = date("M d Y", strtotime($aRow->end_date));
            // $row[] = '<div class="btn-group">
            //     <button aria-expanded="false" data-toggle="dropdown" class="btn btn-info btn-xs btn-outline dropdown-toggle waves-effect waves-light" type="button">Action <span class="caret"></span></button>
            //     <ul role="menu" class="dropdown-menu">
            //         <li><a class="delete-data" data-id="' . $aRow->id . '">Delete</a></li>
            //     </ul>
            // </div>';
            $row[] = '<a class="delete-data" data-id="' . $aRow->id . '">Delete</a>';
            //            <li><a href="javascript:void(0);" class="change-status" data-id="'. $aRow->id .'" data-status="'. $aRow->status .'">'. $status .'</a></li>
            $output['data'][] = $row;
        }

        echo json_encode($output);
        exit;
    }

    public function addSalesData()
    {
        if (!(parent::checkWritePrivilege(13))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');

        return view('hotels.add-sales-data', compact('MasterHotel'));
    }

    public function addSalesRequest(Request $request)
    {
        // echo "<pre>";print_r($request->all());exit;
        $validate = Validator::make($request->all(), [
            // 'hotel_id' => 'required|string',
            // 'rooms' => 'required|string',
            // 'hotel_name' => 'required|string',
            'check_date' => 'required|string',
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('add-sales-data')->withErrors($validate)->withInput();
        } else {
            $check_date = explode(' - ', $request->check_date);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
            $rooms = json_decode($request->rooms, 1);

            $BlockData = HotelSale::whereIn('hotel_id', $request->hotel_id)
                ->where(function ($query) use ($start_date, $end_date) {
                    $query->whereRaw("(start_date <= '". $start_date ."' AND end_date >= '". $end_date ."')");
                    $query->orWhereRaw("(start_date >= '". $start_date ."' AND end_date <= '". $end_date ."')");
                    $query->orWhereBetween('start_date', [$start_date, $end_date]);
                    $query->orWhereBetween('end_date', [$start_date, $end_date]);
                })->get()->toarray();
            if (empty($BlockData)) {
                $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;

                foreach ($request->hotel_id as $key => $value) {
                    $MasterHotel = MasterHotel::find($value);
                    $HotelSale[$key] = [
                        'vendor_id' => $vendor_id,
                        'hotel_id' => $value,
                        'hotel_name' => $MasterHotel->name,
                        // 'room_id' => $value,
                        // 'room_name' => $HotelRoom->title,
                        'start_date' => $start_date,
                        'end_date' => $end_date,
                        'created_by' => Auth::user()->id,
                    ];
                }
                $save_status = HotelSale::insert($HotelSale);

                if ($save_status) {
                    Session::flash('success', 'Hotel inventory stopped successfully.');
                    return Redirect::to('hotel-sales');
                } else {
                    Session::flash('success', 'Unable to stop hotel inventory.');
                    return Redirect::to('add-sales-data');
                }
            } else {
                Session::flash('success', "Inventory already stopped in between these date. please change the date and try again!");
                return Redirect::to('add-sales-data');
            }
        }
    }

    public function offlineHotelOrder()
    {
        if (!(parent::checkViewPrivilege(29))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $adminUser = (Auth::user()->role == 2 || Auth::user()->id == 4310) ? 1 : 0;
        //        $CityDetail = City::where(['state_id' => '4013'])->pluck('name', 'id')->toArray();
        $CityDetail = MasterHotel::select(DB::raw('DISTINCT(place) AS city'))->where('status', 'publish')->get()->pluck('city', 'city');
        $CountryData = Country::pluck('name', 'id');
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id');

        return view('hotels.offline-order', compact('MasterHotel', 'CityDetail', 'CountryData', 'adminUser'));
    }

    public function createOfflineOrder(Request $request)
    {
        if (!(parent::checkWritePrivilege(29))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
            //    echo "<pre>";print_r($request->all());exit;
        $BookStatus = 1;
        $service = explode('~', $request->service_name_id);
        $check_date = explode(' - ', $request->check_date);
        // $chko_date = ($check_date[0] == $check_date[1]) ? date("Y-m-d", strtotime($check_date[1])) : date("Y-m-d", strtotime($check_date[1]  . '-1 days'));
        // $BlockedHotel = BlockedHotel::where('hotel_id', $service[1])
        //     ->whereBetween('block_date', [date("Y-m-d", strtotime($check_date[0])), $chko_date])
        //     ->get()->toArray();
        // if (!empty($BlockedHotel)) {
        //     Session::flash('success', 'The hotel is blocked. Please change date and try again.');
        //     return Redirect::to('offline-order');
        // }
        $state = !empty($request->customer_state) ? explode('~', $request->customer_state) : [];
        $country = !empty($request->customer_country) ? explode('~', $request->customer_country) : [];
        if ($check_date[0] == $check_date[1]) {
            $days = 1;
        } else {
            $difference = strtotime($check_date[1]) - strtotime($check_date[0]);
            $days = round($difference / (60 * 60 * 24));
        }
        $room_details = json_decode($request->room_details, 1);
        $chko_date = ($check_date[0] == $check_date[1]) ? date("Y-m-d", strtotime($check_date[1])) : date("Y-m-d", strtotime($check_date[1]  . '-1 days'));
        $BlockedHotel = BlockedHotel::where('hotel_id', $service[1])
            ->whereBetween('block_date', [date("Y-m-d", strtotime($check_date[0])), $chko_date])
            ->pluck('rooms')->toArray();
        $BlockedRooms = array();
        if (!empty($BlockedHotel)) {
            $BlockedRoomsStr = implode(",", $BlockedHotel);
            $BlockedRooms = explode(",", $BlockedRoomsStr);
            $BlockedRooms = array_unique($BlockedRooms);
        }
        $available_rooms = array();
        for ($i = 0; $i < $days; $i++) {
            $checkDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . $i . ' days'));
            foreach ($room_details as $value) {
                if (!empty($BlockedRooms) && in_array($value['id'], $BlockedRooms)) {
                    $BookStatus = 0;
                }
                $MasterInventory = MasterInventory::where(['date' => $checkDate, 'room_id' => $value['id']])->first();
                $total_available = !empty($MasterInventory) ? $MasterInventory->total_available : 0;
                if (array_key_exists($checkDate, $available_rooms) && array_key_exists($value['id'], $available_rooms[$checkDate])) {
                    $available_rooms[$checkDate][$value['id']]['available'] = $total_available;
                    $available_rooms[$checkDate][$value['id']]['request'] += 1;
                } else {
                    $available_rooms[$checkDate] = array($value['id'] => ['available' => $total_available, 'request' => 1]);
                }
            }
        }
        foreach ($available_rooms as $dates) {
            foreach ($dates as $rooms) {
                if ($rooms['available'] < $rooms['request']) {
                    $BookStatus = 0;
                    break 2;
                }
            }
        }
        if ($BookStatus == 0) {
            Session::flash('failure', 'Sorry!, the rooms you have selected not available. Please change date and try again.');
            return Redirect::to('offline-order');
        }

        $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $VendorData = User::find($vendor_id);

        $lastIdData = OrderMaster::orderBy('id', 'desc')->first();
        $lastId = !empty($lastIdData) ? $lastIdData->id + 1 : 1;
        $booking_id = 'OT-' . time() . '-' . $vendor_id . '-' . $lastId;

        $MasterHotel = MasterHotel::find($service[1]);
        $userId = null;
        if ((Auth::user()->user_role == 'agent_staff')) {
            $userId = Auth::user()->id;
        } else {
            $UserDetails = User::where('email', $request->customer_email)->orWhere('phone', $request->customer_phone)->first();
            if (!empty($UserDetails)) {
                $userId = $UserDetails->id;
            } else {
                $NewUser = new User([
                    'email' => $request->customer_email,
                    'password' => bcrypt(rand(10000000, 99999999)),
                    'first_name' => $request->customer_name,
                    'phone' => $request->customer_phone,
                    'pincode' => $request->zipcode,
                    'address' => $request->customer_address1,
                    'address2' => $request->address2,
                    'country' => !empty($country) ? $country[1] : null,
                    'state' => !empty($state) ? $state[1] : null,
                    'city' => $request->customer_city,
                    'vendor_id' => 0,
                    'role' => 4,
                    'access_type' => 'customer',
                    'login_type' => 'email',
                    'status' => 1,
                    'create_account_approval' => 0
                ]);
                if ($NewUser->save()) {
                    $userId = $NewUser->id;
                }
            }
        }

        $cart_details = json_decode($request->cart_details, 1);
        $room_data = array();
        $rooms_array = array();
        foreach ($cart_details as $value) {
            $room_data[$value['roomId']] = array('room_name' => $value['roomName'], 'quantity' => count($value['guestData']));
            array_push($rooms_array, $value['roomId']);
        }
        $total_room_category = count($cart_details);
        $room_slug = implode('~', $rooms_array);

        //        $difference = strtotime($check_date[1]) - strtotime($check_date[0]);
        //        $days = round($difference / (60 * 60 * 24));
        $room_details = json_decode($request->room_details, 1);
        $extra_guests = $extra_guest_price = 0;
        foreach ($room_details as $value) {
            $extra_guests += $value['extra_bed'];
            $extra_guest_price += $value['extra_bed'] * $value['extra_bed_price'] * $days;
        }
        $invoice_id = '';
        $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))->where('service_type', 'hotel')->where('status', '!=', 'partially-cancelled')->first();
        if ($LastOrder->totOrder > 0) {
            $LastInvoiceId = (int)$LastOrder->totOrder + 1;
            $invoice_id = date('dmY') . 'H00' . $LastInvoiceId;
        } else {
            $invoice_id = date('dmY') . 'H001';
        }
        $status = (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) ? 'completed' : 'pending';
        $payment_status = (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) ? 'success' : 'pending';
        $payment_method = (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) ? $request->payment_gateway : '';
        $Paytm_Mid = '';
        $split_status = 0;
        if ($request->payment_gateway == 'paytm') {
            $Paytm_Mid = $MasterHotel->paytm_mid;
            $split_status = 1;
        } elseif ($request->payment_gateway == 'hdfc') {
            $Paytm_Mid = $MasterHotel->hdfc_mid;
            $split_status = 0;
        }
        $admin_amount = $vendor_amount = 0;
        if (!empty($vendorData)) {
            $admin_percent = $vendorData->admin_commission;
            if (!empty($Paytm_Mid) && $admin_percent > 0) {
                $vendor_amount = $request->total_order_price - ceil($request->total_order_price * ($admin_percent / 100));
                $admin_amount = $request->total_order_price - $vendor_amount;
            } else {
                $admin_amount = $request->total_order_price;
                $vendor_amount = 0;
            }
        }
        $order_type = (Auth::user()->user_role == 'agent_staff') ? Auth::user()->first_name : 'offline';

        $invoice_serial = '';
        // if ($request->payment_gateway == 'cash') {
        //     if ($vendor_id == 3) {
        //         $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
        //                     ->where(['service_type' => 'hotel', 'vendor_id' => 3, 'payment_status' => 'success'])
        //                     ->whereRaw("(status = 'cancelled' OR status = 'completed')")
        //                     ->first();
        //         if ($LastOrder->totOrder > 0) {
        //             $LastInvoiceId = (int)$LastOrder->totOrder + 1;
        //             $invoice_serial = $MasterHotel->serial_prefix .'00'. $LastInvoiceId;
        //         } else {
        //             $invoice_serial = $MasterHotel->serial_prefix .'001';
        //         }
        //     }
        // }

        $OrderMaster = new OrderMaster([
            'order_id' => $booking_id,
            'invoice_id' => $invoice_id,
            'invoice_serial' => $invoice_serial,
            'vendor_id' => $vendor_id,
            'vendor_name' => $VendorData->company,
            'order_type' => $order_type,
            'customer_id' => $userId,
            'customer_name' => trim($request->customer_name),
            'customer_email' => trim($request->customer_email),
            'customer_phone' => trim($request->customer_phone),
            'customer_address1' => trim($request->customer_address1),
            'customer_city' => parent::cleanString(trim($request->customer_city)),
            'customer_state' => !empty($state) ? parent::cleanString(trim($state[0])) : '',
            'customer_zipcode' => trim($request->customer_zipcode),
            'gst_regd_no' => trim($request->gst_regd_no),
            'gst_company_name' => trim($request->gst_company_name),
            'gst_company_address' => trim($request->gst_company_address),
            'customer_country' => !empty($country) ? parent::cleanString(trim($country[0])) : '',
            'book_naration' => addslashes(trim($request->book_naration)),
            'service_type' => 'hotel',
            'service_name' => $service[0],
            'service_name_id' => $service[1],
            'service_city' => $request->service_city,
            'start_date' => date("Y-m-d", strtotime($check_date[0])),
            'end_date' => date("Y-m-d", strtotime($check_date[1])),
            'room_request' => $request->room_details,
            'room_details' => json_encode($room_data),
            'room_slug' => $room_slug,
            'start_time' => $MasterHotel->check_in_time,
            'end_time' => $MasterHotel->check_out_time,
            'total_room_category' => $total_room_category,
            'total_rooms' => $request->total_rooms,
            'total_guests' => $request->total_adult + $request->total_child,
            'total_adults' => $request->total_adult,
            'total_child' => $request->total_child,
            'extra_guests' => $extra_guests,
            'extra_person_price' => $extra_guest_price,
            'total_service_price' => $request->total_room_price,
            'sub_total_price' => $request->sub_total_price,
            'coupon_name' => $request->coupon_name,
            'coupon_code' => $request->coupon_code,
            'coupon_amount' => $request->coupon_amount,
            'tax_percentage' => ($request->tax_amount > 0) ? $request->tax_percentage : 0,
            'tax_amount' => $request->tax_amount,
            'service_charge' => $request->service_charge,
            'total_order_price' => $request->total_order_price,
            'status' => $status,
            'payment_gateway' => $request->payment_gateway,
            'payment_method' => $payment_method,
            'payment_status' => $payment_status,
            'split_initiate_status' => $split_status,
            'admin_amount' => $admin_amount,
            'vendor_amount' => $vendor_amount,
            'book_from' => 'live',
            'request_from' => 'web'
        ]);

        if ($OrderMaster->save()) {
            $OrderMasterId = $OrderMaster->id;
            $OrderMasterNew = OrderMaster::find($OrderMasterId);
            $OrderDetailsData = array();
            $count = 0;
            $room_no = 1;
            $invoice_serial = '';
            if (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) {
                // Generate Qr Code
                require_once public_path('QrCode/generateQrCode.php');
                $QrCodeData = array(
                    'invoiceId' => $OrderMasterNew->invoice_id,
                    'orderId' => $OrderMasterNew->order_id,
                    'txnId' => $OrderMasterNew->transaction_id,
                    'serviceType' => $OrderMasterNew->service_type,
                );
                $QrCode = generateQrCode(json_encode($QrCodeData));
                $OrderMasterNew->qr_code = $QrCode;
                $OrderMasterNew->qr_verified = 0;

                // if ($OrderMasterNew->vendor_id == 3) {
                if (date("Y-m-d", strtotime($OrderMasterNew->created_at)) >= "2023-04-01" && $OrderMasterNew->vendor_id == 1) {
                    // $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
                    //             ->where(['service_type' => 'hotel', 'vendor_id' => 3, 'payment_status' => 'success'])
                    //             ->where('status', '!=', 'partially-cancelled')
                    //             ->where('order_type', '!=', 'online')
                    //             ->first();
                    $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
                                ->where(['service_type' => 'hotel', 'service_name_id' => $OrderMasterNew->service_name_id, 'payment_status' => 'success'])
                                ->where('status', '!=', 'partially-cancelled')
                                ->where('created_at', '>=', date("Y-m-d", strtotime("2023-04-01")))
                                ->first();
                    if ($LastOrder->totOrder > 0) {
                        $LastInvoiceId = (int)$LastOrder->totOrder;
                        $invoice_serial = $MasterHotel->serial_prefix .'0'. $LastInvoiceId;
                    } else {
                        $invoice_serial = $MasterHotel->serial_prefix .'01';
                    }
                    OrderMaster::find($OrderMasterNew->id)->update(['invoice_serial' => $invoice_serial]);
                    // if ($LastOrder->totOrder > 0) {
                    //     $LastInvoiceId = (int)$LastOrder->totOrder;
                    //     $invoice_serial = 'C00'. $LastInvoiceId;
                    // } else {
                    //     $invoice_serial = 'C001';
                    // }
                } elseif ($OrderMasterNew->vendor_id == 3) {
                    $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
                                ->where(['service_type' => 'hotel', 'service_name_id' => $OrderMasterNew->service_name_id, 'payment_status' => 'success'])
                                ->where('status', '!=', 'partially-cancelled')
                                ->where('created_at', '>=', date("Y-m-d", strtotime("2023-09-14")))
                                ->first();
                    if ($LastOrder->totOrder > 0) {
                        $LastInvoiceId = (int)$LastOrder->totOrder;
                        $invoice_serial = $MasterHotel->serial_prefix .'0'. $LastInvoiceId;
                    } else {
                        $invoice_serial = $MasterHotel->serial_prefix .'01';
                    }
                    OrderMaster::find($OrderMasterNew->id)->update(['invoice_serial' => $invoice_serial]);
                }
            }
            $OrderMasterNew->invoice_serial = $invoice_serial;

            $Pricing_data = json_decode($request->pricing_details, 1);
            $OrderLogData = array();
            //            $GSTData = GstDetail::select(DB::raw('sum(value) AS totTaxPercent'))->first();
            if ($MasterHotel->gst_applicable == 1) {
                $GstTable = GstTable::where(['vendor_id' => $MasterHotel->vender_id, 'service_type' => 'hotel'])
                    ->orderBy('min_amount', 'asc')
                    ->pluck('gst', 'min_amount')->toArray();
                $GstDetails = array();
                if (!empty($GstTable)) {
                    foreach ($GstTable as $k => $gst) {
                        $GstDetails[$k] = json_decode($gst, 1);
                    }
                } else {
                    $GstDetails[0] = $GSTData;
                }
                $GstMin = array_keys($GstDetails);
            }
            $GstShowData = $tax_array = array();
            $total_gst = $total_coupon_amt = $SubTotal = 0;

            require_once public_path('paytm_lib/config_paytm.php');
            if ($request->payment_gateway == 'hdfc') {
                $PropertyAccount = PropertyAccount::where(['service_type' => $OrderMasterNew->service_type, 'service_id' => $OrderMasterNew->service_name_id])->first();
                if (!empty($PropertyAccount) && PAYTM_ENVIRONMENT == 'PROD') {
                    $HDFC_KEY = $PropertyAccount->hdfc_key;
                    $HDFC_SALT = $PropertyAccount->hdfc_salt;
                    $MERCHANT_ID = $PropertyAccount->hdfc_mid;
                }
                $txn_id = "TXN" . time() . rand(10000, 99999999);

                $command = "create_invoice";
                $var1_arr = array(
                    'amount' => $OrderMasterNew->total_order_price,
                    'txnid' => $txn_id,
                    'productinfo' => parent::cleanString($OrderMasterNew->service_name),
                    'firstname' => $OrderMasterNew->customer_name,
                    'email' => $OrderMasterNew->customer_email,
                    'phone' => $OrderMasterNew->customer_phone,
                    'address1' => parent::cleanString($OrderMasterNew->customer_address1),
                    'city' => parent::cleanString($OrderMasterNew->customer_city),
                    'state' => parent::cleanString($OrderMasterNew->customer_state),
                    'country' => parent::cleanString($OrderMasterNew->customer_country),
                    'zipcode' => $OrderMasterNew->customer_zipcode,
                    'validation_period' => 30,
                    'send_email_now' => '1',
                    'send_sms' => '1',
                    "time_unit" => "M"
                );
                $var1 = json_encode($var1_arr);
                $hash_str = $HDFC_KEY . '|' . $command . '|' . $var1 . '|' . $HDFC_SALT;
                $hash = strtolower(hash('sha512', $hash_str));
                $r = array('key' => $HDFC_KEY, 'hash' => $hash, 'command' => $command, 'var1' => $var1);
                $qs = http_build_query($r);
                $wsUrl = VERIFY_URL;

                $c = curl_init();
                curl_setopt($c, CURLOPT_URL, $wsUrl);
                curl_setopt($c, CURLOPT_POST, 1);
                curl_setopt($c, CURLOPT_POSTFIELDS, $qs);
                curl_setopt($c, CURLOPT_CONNECTTIMEOUT, 30);
                curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
                curl_setopt($c, CURLOPT_SSL_VERIFYHOST, 0);
                curl_setopt($c, CURLOPT_SSL_VERIFYPEER, 0);
                $o = curl_exec($c);
                // if (curl_errno($c)) {
                //     $sad = curl_error($c);
                //     throw new Exception($sad);
                // }
                curl_close($c);
                $verify_response = json_decode($o, true);
                if (isset($verify_response['Status']) && $verify_response['Status'] == 'Success' && !empty($verify_response['URL'])) {
                    $link_expiry = date("Y-m-d H:i:s", strtotime('+30 minutes'));
                    $PaymentHistory = new PaymentHistory([
                        'order_id' => $OrderMasterNew->order_id,
                        'vendor_id' => $OrderMasterNew->vendor_id,
                        'user_id' => $OrderMasterNew->customer_id,
                        'payment_method' => 'hdfc',
                        'transaction_id' => $txn_id,
                        'amount' => $OrderMasterNew->total_order_price,
                        'product_info' => parent::cleanString($OrderMasterNew->service_name),
                        'first_name' => $OrderMasterNew->customer_name,
                        'email' => $OrderMasterNew->customer_email,
                        'phone' => $OrderMasterNew->customer_phone,
                        'address1' => parent::cleanString($OrderMasterNew->customer_address1),
                        'city' => parent::cleanString($OrderMasterNew->customer_city),
                        'state' => parent::cleanString($OrderMasterNew->customer_state),
                        'country' => parent::cleanString($OrderMasterNew->customer_country),
                        'zipcode' => $OrderMasterNew->customer_zipcode,
                        'udf1' => $OrderMasterNew->invoice_id,
                        'udf2' => $OrderMasterNew->vendor_id,
                        'udf3' => $OrderMasterNew->vendor_name,
                        'udf4' => $OrderMasterNew->service_type,
                        'status' => 'pending'
                    ]);
                    $PaymentHistory->save();
                    $payment_id = $PaymentHistory->id;

                    $OrderMasterNew->offline_short_url = $verify_response['URL'];
                    $OrderMasterNew->offline_long_url = $verify_response['URL'];
                    $OrderMasterNew->offline_link_expiry = $link_expiry;
                    $OrderMasterNew->payment_id = $payment_id;
                    $OrderMasterNew->transaction_id = $txn_id;
                    $OrderMasterNew->hdfc_key = $HDFC_KEY;
                    $OrderMasterNew->hdfc_salt = $HDFC_SALT;
                    $OrderMasterNew->paytm_mid = $MERCHANT_ID;
                } else {
                    OrderMaster::find($OrderMasterId)->delete();
                    Session::flash('failure', "Sorry!, Could not able to place order due to some technical issue in generating payment link. Please try again after some time.");
                    return Redirect::to('offline-order');
                }
            }
            //            require_once public_path('paytm_lib/encdec_paytm.php');
            //            if ($request->payment_gateway == 'paytm') {
            //                $paytmParams = array();
            //                $expiryDate = date("Y-m-d H:i:s", strtotime("+15 minutes"));
            //                $paytmParams["body"] = array(
            //                    "mid" => PAYTM_MERCHANT_MID,
            //                    "linkType" => "GENERIC",
            //                    "linkDescription" => "Odisha Tourism Payment",
            //                    "linkName" => $invoice_id,
            //                    "amount" => $OrderMasterNew->total_order_price,
            //                    "sendSms" => true,
            //                    "sendEmail" => true,
            //                    "expiryDate" => date("d/m/Y H:i:s", strtotime($expiryDate)),
            //                    "partialPayment" => false,
            //                    "maxPaymentsAllowed" => 1,
            //                    "customerContact" => array("customerName" => $OrderMasterNew->customer_name, "customerEmail" => $OrderMasterNew->customer_email, "customerMobile" => $OrderMasterNew->customer_phone)
            //                );
            //                if (!empty($OrderMasterNew->paytm_mid)) {
            //                    $splitSettlementInfo['splitMethod'] = 'AMOUNT';
            //                    $splitSettlementInfo['splitInfo'][] = array('mid' => $OrderMasterNew->paytm_mid, 'amount' => $OrderMasterNew->vendor_amount);
            //                    $paytmParams["body"]["splitSettlementInfo"] = $splitSettlementInfo;
            //                }
            //
            //                $checksum = generateSign($paytmParams["body"], PAYTM_MERCHANT_KEY);
            //                $paytmParams["head"] = array(
            //                    "tokenType" => "AES",
            //                    "signature" => $checksum
            //                );
            //                $post_data = json_encode($paytmParams, JSON_UNESCAPED_SLASHES);
            //                $url = "https://securegw-stage.paytm.in/link/create";
            //                if (PAYTM_ENVIRONMENT == 'PROD') {
            //                    $url = "https://securegw.paytm.in/link/create";
            //                }
            //                $ch = curl_init($url);
            //                curl_setopt($ch, CURLOPT_POST, true);
            //                curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);
            //                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            //                curl_setopt($ch, CURLOPT_HTTPHEADER, array("Content-Type: application/json"));
            //                $response = curl_exec($ch);
            //                $response = json_decode($response, 1);
            //
            //                if ($response['body']['resultInfo']['resultStatus'] == 'SUCCESS') {
            //                    $linkId = $response['body']['linkId'];
            //                    $longUrl = $response['body']['longUrl'];
            //                    $shortUrl = $response['body']['shortUrl'];
            //
            //                    $OrderMasterNew->offline_link_id = $linkId;
            //                    $OrderMasterNew->offline_short_url = $shortUrl;
            //                    $OrderMasterNew->offline_long_url = $longUrl;
            //                    $OrderMasterNew->offline_link_expiry = $expiryDate;
            //                } else {
            //                    OrderMaster::find($OrderMasterId)->delete();
            //                    Session::flash('success', "Sorry!, Could not able to place order due to some technical issue in generating payment link. Please try again after some time.");
            //                    return Redirect::to('offline-order');
            //                }
            //            }

            foreach ($room_details as $value) {
                $HotelRoom = HotelRoom::find($value['id']);
                $countr = 0;
                for ($i = 0; $i < $days; $i++) {
                    $checkInDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . $i . ' days'));
                    $checkOutDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . ($i + 1) . ' days'));
                    if ($check_date[0] == $check_date[1]) {
                        $checkOutDate = $checkInDate;
                    }
                    $is_seasonal_added = ($Pricing_data[$value['id']][$checkInDate]['actual_price'] != $Pricing_data[$value['id']][$checkInDate]['price']) ? 1 : 0;
                    $seasonal_price = $Pricing_data[$value['id']][$checkInDate]['offer_value'];
                    $extra_bed_price = floatval($value['extra_bed_price']);
                    $total_extra_bed_price = $value['extra_bed'] * floatval($value['extra_bed_price']);

                    $unit_total_price = $Pricing_data[$value['id']][$checkInDate]['actual_price'] + $total_extra_bed_price;
                    $seasonal_type = 'none';
                    if ($Pricing_data[$value['id']][$checkInDate]['actual_price'] > $Pricing_data[$value['id']][$checkInDate]['price']) {
                        $unit_total_price -= $seasonal_price;
                        $seasonal_type = 'minus';
                    } elseif ($Pricing_data[$value['id']][$checkInDate]['actual_price'] < $Pricing_data[$value['id']][$checkInDate]['price']) {
                        $unit_total_price += $seasonal_price;
                        $seasonal_type = 'plus';
                    }
                    $only_room_price = $Pricing_data[$value['id']][$checkInDate]['price'];
                    $room_price = ($Pricing_data[$value['id']][$checkInDate]['price'] + $total_extra_bed_price);
                    $coupon_amt = $only_room_price * ($request->coupon_percent / 100);
                    $price = $room_price - $coupon_amt;

                    $unit_tax_amount = 0;
                    $room_total_price = $unit_total_price;
                    $tax_percent = $tax_amount = 0;
                    //                    if (($Pricing_data[$value['id']][$checkInDate]['price'] * $days) > 1000  && $MasterHotel->gst_applicable == 1) {
                    //                        $unit_tax_amount = $Pricing_data[$value['id']][$checkInDate]['price'] * ($GSTData->totTaxPercent/100);
                    //                        $room_total_price += $unit_tax_amount;
                    //                    }
                    if ($MasterHotel->gst_applicable == 1) {
                        $filter_res = array_filter($GstMin, function ($n) use ($price) {
                            return $n <= $price;
                        });
                        if (!empty($filter_res)) {
                            $tempr = $GstDetails[end($filter_res)];
                            foreach ($tempr as $g_name => $g_val) {
                                $tax_percent += $g_val;
                                $tax_amount += $price * ($g_val / 100);
                            }
                        }
                    }
                    $room_total_price = ceil($price + $tax_amount);

                    $OrderDetailsData[$count] = [
                        'order_id' => $booking_id,
                        'order_master_id' => $OrderMasterId,
                        'service_type' => 'hotel',
                        'service_name' => $service[0],
                        'service_name_id' => $service[1],
                        'service_city' => $request->service_city,
                        'start_date' => $checkInDate,
                        'end_date' => $checkOutDate,
                        'start_time' => $MasterHotel->check_in_time,
                        'end_time' => $MasterHotel->check_out_time,
                        'room_number' => $room_no,
                        'service_item_id' => $value['id'],
                        'service_item_name' => $HotelRoom->title,
                        'service_item_price' => $Pricing_data[$value['id']][$checkInDate]['actual_price'],
                        'total_guests' => $value['adult'] + $value['child'],
                        'total_adult' => $value['adult'],
                        'total_child' => $value['child'],
                        'extra_bed' => $value['extra_bed'],
                        'extra_bed_price' => $extra_bed_price,
                        'total_extrabed_price' => $total_extra_bed_price,
                        'is_seasonal_added' => $is_seasonal_added,
                        'seasonal_type' => $seasonal_type,
                        'seasonal_price' => $seasonal_price,
                        'unit_total_price' => $unit_total_price,
                        'coupon_amount' => ceil($coupon_amt),
                        'service_item_quantity' => 1,
                        'tax_percentage' => round($tax_percent, 2),
                        'tax_amount' => ceil($tax_amount),
                        'total_room_price' => $room_total_price,
                        'status' => $status
                    ];
                    $MasterInventory = MasterInventory::where(['hotel_id' => $service[1], 'room_id' => $value['id'], 'date' => $checkInDate])->first();
                    if (!empty($MasterInventory)) {
                        $MasterInventory->total_available -= 1;
                        $MasterInventory->total_booked += 1;
                        if ($status == 'completed') {
                            $MasterInventory->total_offline_completed += 1;
                        } else {
                            $MasterInventory->total_offline_pending += 1;
                        }
                        $MasterInventory->save();
                    }
                    if (array_key_exists(($countr), $OrderLogData) && $OrderLogData[$countr]['room_id'] == $value['id'] && $OrderLogData[$countr]['date'] == $checkInDate) {
                        $OrderLogData[$countr]['total_booked'] += 1;
                    } else {
                        $OrderLogData[$count] = [
                            'vendor_id' => $request->vendor_id,
                            'order_id' => $booking_id,
                            'service_id' => $service[1],
                            'room_id' => $value['id'],
                            'date' => $checkInDate,
                            'total_booked' => 1,
                            'created_by' => Auth::user()->id
                        ];
                    }
                    $count++;
                    $countr++;
                }
                $room_no++;
            }
            OrderLog::insert($OrderLogData);
            OrderDetail::insert($OrderDetailsData);

            $RoomDetails = json_decode($OrderMasterNew->room_details, 1);
            foreach ($RoomDetails as $roomId => $room) {
                $HotelRoom = HotelRoom::find($roomId);
                for($i = 0; $i < $days; $i++) {
                    $checkInDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . $i . ' days'));
                    $MasterInventory = MasterInventory::where(['hotel_id' => $service[1],'room_id' => $roomId,'date' => $checkInDate])->first();
                    $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $MasterInventory->date])
                                    ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                    ->first();
                    if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id) && !empty($MasterInventory)) {
                        $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                    ->where('block_date', $MasterInventory->date)
                                    ->where('rooms', $MasterInventory->room_id)
                                    ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                    ->get()->toArray();
                        $closed = 'false';
                        if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                            $closed = "true";
                        }
                        $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                    <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                        <AvailRateUpdate locatorID="1">
                                            <DateRange from="'. $checkInDate . '" to="' . $checkInDate .'"/>
                                            <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                        </AvailRateUpdate>
                                    </AvailRateUpdateRQ>';
                        DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('offline_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                        DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('offline_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                    }
                    if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id) && !empty($MasterInventory)) {
                        $closed = "Open";
                        $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                    ->where('block_date', $MasterInventory->date)
                                    ->where('rooms', $MasterInventory->room_id)
                                    ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                    ->get()->toArray();
                        if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                            $closed = "Close";
                        }
                        $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                        if (!empty($InvRateplanData)) {
                            $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                        <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                            <AvailStatusMessage BookingLimit="'. $total_available .'">
                                                <StatusApplicationControl Start="'. $checkInDate .'" End="'. $checkInDate .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                <RestrictionStatus Status="'. $closed .'" />
                                            </AvailStatusMessage>
                                        </AvailStatusMessages>
                                    </OTA_HotelAvailNotifRQ>';
                            DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('offline_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                        }
                    }
                }
            }

            if (!empty($request->coupon_code)) {
                $Coupon = Coupon::where('coupon_code', $request->coupon_code)->first();
                if (!empty($Coupon)) {
                    $Coupon->already_used = $Coupon->already_used + 1;
                    $Coupon->save();
                }
            }
            $Vendor = User::find($OrderMasterNew->vendor_id);
            $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
            if (!empty($HotelInvoice)) {
                $Subject = $HotelInvoice->subject . ' - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                $room_html = '';

                foreach ($RoomDetails as $value) {
                    $room_html .= $value['quantity'] . ' ' . $value['room_name'] . ', ';
                }
                $room_html = trim($room_html, ', ');
                $check_date = date("d M Y", strtotime($OrderMasterNew->start_date)) . ' - ' . date("d M Y", strtotime($OrderMasterNew->end_date));
                $Coupon_percent = $sgst = $cgst = 0;
                $difference = strtotime(date("Y-m-d", strtotime($OrderMasterNew->end_date))) - strtotime(date("Y-m-d", strtotime($OrderMasterNew->start_date)));
                $totalNight = floor($difference / (60 * 60 * 24));
                $totalNight = ($totalNight == 0) ? 1 : $totalNight;

                $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                $hotelRegdCompany = (!empty($MasterHotel->gst_legal_name)) ? $MasterHotel->gst_legal_name : 'N/A';

                $customerGSTNo = (!empty($OrderMasterNew->gst_regd_no)) ? '<u><b>GSTN No: '. $OrderMasterNew->gst_regd_no .'</b></u>' : '';
                $customerGSTCompany = (!empty($OrderMasterNew->gst_company_name)) ? '<u><b>Company Name: '. $OrderMasterNew->gst_company_name .'</b></u>' : '';

                $maplocation = 'https://maps.google.com/maps?q=loc:'. $MasterHotel->map_lat .','. $MasterHotel->map_lng;
                $mapImage = $this->site . 'images/frontend/MAP.jpg';
                $txn_id = !empty($OrderMasterNew->transaction_id) ? $OrderMasterNew->transaction_id : 'N/A';

                $OrderDeatil = OrderDetail::select('service_item_name', DB::raw('count(service_item_id) as totalRoom'), DB::raw('sum(service_item_id) as totQty'), DB::raw('sum(unit_total_price - total_extrabed_price) as totalRoomPrice'), DB::raw('sum(total_extrabed_price) as totextraBedPrice'), DB::raw('sum(extra_bed) as extraBed'))
                    ->where('order_master_id', $OrderMasterNew->id)
                    ->groupBy('service_item_id')
                    ->get();
                $room_pricing = '';
                foreach ($OrderDeatil as $value) {
                    $rate = $value->totalRoomPrice / $value->totalRoom;
                    $roomQty = $value->totalRoom / $totalNight;
                    $extraPerson = $value->extraBed / $totalNight;

                    $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $OrderMasterNew->invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $OrderMasterNew->service_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->service_item_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totalRoomPrice, 2) . '</td></tr>';
                    if ($value->extraBed > 0) {
                        $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person (' . $extraPerson . ')</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice / $value->extraBed, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice, 2) . '</td></tr>';
                    }
                }
                $discount = !empty($OrderMasterNew->coupon_amount) ? number_format($OrderMasterNew->coupon_amount, 2) : '0.00';
                $tspinword = parent::AmountInWords($OrderMasterNew->total_service_price);
                $payment_method = ($OrderMasterNew->payment_method == 'credit') ? 'N/A' : strtoupper($OrderMasterNew->payment_method);

                $customer_address = $OrderMasterNew->customer_address1;
                $customer_address .= !empty($OrderMasterNew->customer_city) ? ',<br>'. $OrderMasterNew->customer_city : '';
                $customer_address .= !empty($OrderMasterNew->customer_state) ? ',<br>'. $OrderMasterNew->customer_state : '';
                $customer_address .= !empty($OrderMasterNew->customer_country) ? ',<br>'. $OrderMasterNew->customer_country : '';
                $customer_address .= !empty($OrderMasterNew->customer_zipcode) ? ', '. $OrderMasterNew->customer_zipcode : '';

                $Message = str_replace(
                    array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~usergstno~", "~usergstcompany~", "~hoteladdress~", "~hotelemail~", "~hotelgst~", "~hotelgstcompany~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~", "~tspinword~", "~payuid~"),
                    array($this->site, $OrderMasterNew->customer_name, $OrderMasterNew->customer_phone, $OrderMasterNew->customer_email, $customer_address, $customerGSTNo, $customerGSTCompany, $MasterHotel->real_address, $MasterHotel->contact_email, $hotelGSTNo, $hotelRegdCompany, $this->site . $Vendor->photo, date("d M Y h:i a", strtotime($OrderMasterNew->created_at)) .'<br><b>'. $invoice_serial .'</b>', $room_pricing, number_format($OrderMasterNew->total_service_price, 2), $discount, number_format($OrderMasterNew->sub_total_price, 2), number_format($OrderMasterNew->tax_amount, 2), number_format($OrderMasterNew->total_order_price, 2), $payment_method, $txn_id, $OrderMasterNew->coupon_name, $tspinword, 'N/A'),
                    $HotelInvoice->source
                );

                if (Auth::user()->user_role == 'agent_staff') {
                    $Subject = Auth::user()->first_name .' - '. $HotelInvoice->subject . ' - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                    $Message = str_replace('Disclaimer: This is an electronically generated invoice, hence does not require a signature.', 'Naration: '. $OrderMasterNew->book_naration, $Message);
                }

                if (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) {
                    $ConfirmTemplate = EmailTemplate::where('ref_code', 'hotelConfirmMail')->first();
                    if (!empty($ConfirmTemplate)) {
                        $SubjConfirm = $ConfirmTemplate->subject . ' - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                        $guest_html = ($OrderMasterNew->total_child > 0) ? '<strong>Adult: </strong>'. $OrderMasterNew->total_adults .', <strong>Child (Age 6y and below): </strong>'. $OrderMasterNew->total_child : '<strong>Adult:</strong>'. $OrderMasterNew->total_adults;
                        $msg = str_replace(
                            array("~vendorLogo~", "~username~", "~hotelname~", "~checkindate~", "~checkintime~", "~checkoutdate~", "~checkouttime~", "~nights~", "~totalguest~", "~roomdetails~", "~ordertotal~", "~txnid~", "~paymentmethod~", "~termsconditions~", "~hoteladdress~", "~invoiceid~", "~arrivaldetails~", "~maplocation~", "~mapimage~", "~managername~", "~contactno~"),
                            array($this->site . $Vendor->photo, $OrderMasterNew->customer_name, $OrderMasterNew->service_name, date("d M Y", strtotime($OrderMasterNew->start_date)), $MasterHotel->check_in_time, date("d M Y", strtotime($OrderMasterNew->end_date)), $MasterHotel->check_out_time, $totalNight, $guest_html, $room_html, $OrderMasterNew->total_order_price, $txn_id, strtoupper($OrderMasterNew->payment_gateway), $MasterHotel->terms_conditions, $MasterHotel->real_address, '<h3>'. $OrderMasterNew->service_name .'</h3><b>Booking ID : '. $OrderMasterNew->invoice_id .'</b>', "", $maplocation, $mapImage, $MasterHotel->manager_name, $MasterHotel->reception_contact),
                            $ConfirmTemplate->source
                        );
                        $OrderMasterNew->confimation_voucher = $msg;
                        $msg .= '<div style="margin-top:30px;text-align:center;"><p style="font-family: Segoe UI;color:#333;">Feel free to <a href="https://www.bookodisha.com/tourism/contact">contact us</a> for any further questions or clarifications</p><p style="font-family: Segoe UI;color:#333;"><b>bookodisha.com support team</b></p><p style="font-family: Segoe UI;font-size:11px;color:#999;margin: 0px !important; ">Please do not reply to this message. This email address is automated for delivering outbound messages.<br> Please check the web site for more information&nbsp;<a href="https://www.bookodisha.com/" target="_blank">www.bookodisha.com</a> <br>Copyright &copy; 2022 Odisha Tourism. All rights reserved. <br /> <span style="font-size:16px;"> Powered by&nbsp;&nbsp;&copy;2022-2023&nbsp;<b>Privacy Policy</b><b>&nbsp;</b><b>|&nbsp;</b><b>Odisha Tourism Support</b></span></p><p>&nbsp;</p></div>';
                        if ($OrderMasterNew->vendor_id == 3) {
                            try {
                                Mail::to($OrderMasterNew->customer_email)->bcc($MasterHotel->contact_email)->send(new \App\Mail\RegistrationMailUser($msg, $SubjConfirm));
                            }
                            catch(\Exception $e) {}
                        } else {
                            try {
                                Mail::to($OrderMasterNew->customer_email)->send(new \App\Mail\RegistrationMailUser($msg, $SubjConfirm));
                            }
                            catch(\Exception $e) {}
                        }

                        $sms_txt = $sms_txt_admin = $manager_contact = $reception_contact = '';
                        $SmsTemplate = SmsTemplate::where('ref_code', 'BookingConfirmUser')->first();
                        if (!empty($SmsTemplate)) {
                            $var3 = $var5 = $var7 = '';
                            $var1 = $OrderMasterNew->customer_name;
                            $var2 = $OrderMasterNew->invoice_id;
                            $var4 = $OrderMasterNew->service_name;
                            $var4 = (strlen($var4) > 30) ? substr(utf8_encode($var4), 0, 27) .'...' : $var4;
                            $var6 = "\n" . $OrderMasterNew->vendor_name;
                            $var8 = "\n\n";
                            $var3 = $OrderMasterNew->total_rooms . ' rooms at';
                            $var5 = date("d M Y", strtotime($OrderMasterNew->start_date)) . ' to ' . date("d M Y", strtotime($OrderMasterNew->end_date));
                            $manager_contact = $MasterHotel->contact_number;
                            $reception_contact = $MasterHotel->reception_contact;
                            $var7 = $MasterHotel->reception_contact;

                            $sms_txt = str_replace(array("~var1~", "~var2~", "~var3~", "~var4~", "~var5~", "~var6~", "~var7~", "~var8~"), array($var1, $var2, $var3, $var4, $var5, $var6, $var7, $var8), $SmsTemplate->source);
                            parent::sendSms($OrderMasterNew->customer_phone, $sms_txt, $SmsTemplate->templete_id);
                        }
                        $SmsTemplateAdmin = SmsTemplate::where('ref_code', 'BookingConfirmHotel')->first();
                        if (!empty($SmsTemplateAdmin)) {
                            $var1 = $OrderMasterNew->total_rooms . ' rooms';
                            $var2 = $OrderMasterNew->service_name;
                            $var2 = (strlen($var2) > 30) ? substr(utf8_encode($var2), 0, 27) .'...' : $var2;
                            $var3 = $OrderMasterNew->customer_name;
                            $var4 = ' ' . $OrderMasterNew->customer_phone;
                            $var5 = date("d M Y", strtotime($OrderMasterNew->start_date));
                            $var6 = date("d M Y", strtotime($OrderMasterNew->end_date));
                            $var7 = $OrderMasterNew->invoice_id;

                            $sms_txt_admin = str_replace(array("~var1~", "~var2~", "~var3~", "~var4~", "~var5~", "~var6~", "~var7~"), array($var1, $var2, $var3, $var4, $var5, $var6, $var7), $SmsTemplateAdmin->source);
                            $sms_recipient = array();

                            if (!empty($manager_contact))
                                array_push($sms_recipient, $manager_contact);
                            if (!empty($reception_contact))
                                array_push($sms_recipient, $reception_contact);
                            if (!empty($MasterHotel->additional_phone))
                                $sms_recipient = array_merge($sms_recipient, explode(",", $MasterHotel->additional_phone));
                            if (!empty($sms_recipient)) {
                                $to_sms = implode(',', array_slice($sms_recipient,0,3));
                                parent::sendSms($to_sms, $sms_txt_admin, $SmsTemplateAdmin->templete_id);
                            }
                        }
                    }
                    $OrderMasterNew->invoice = $Message;
                    $frontUrl = str_replace('/tourism/', '/', $this->frontendUrl);
                    $EmailBody = '<div style="display:flex;gap:10px;justify-content:space-between;"><p style="width:70%;">Dear '. $OrderMasterNew->customer_name .',<br><br> please <a href="'. $frontUrl . 'user/booking-history"><b>click here</b></a> to check booking details / cancel booking.<br>Please copy the following url and paste it in your browser if you are unable to click the link. <br><br>'. $frontUrl . 'user/booking-history </p><p style="text-align:right;"><a href="'. $maplocation .'" target="_blank"><img style="border:1px solid #000;padding:6px;border-radius:4px" width="80" height="80" src="'. $mapImage .'" alt=""></a></p></div>';
                    $Message = $EmailBody . $Message;
                } else {
                    $Message = str_replace('This is an electronically generated invoice, hence does not require a signature.', 'This is an estimated invoice for payment. You will get a confirmation voucher and invoice after payment.', $Message);

                    $extraMsg = 'Dear ' . $OrderMasterNew->customer_name . ',<br><br> Please <a href="' . $OrderMasterNew->offline_short_url . '"><strong>click here</strong></a> to complete the payment for booking ' . $OrderMasterNew->invoice_id . ' of amount Rs. ' . number_format($OrderMasterNew->total_order_price, 2);
                    $extraMsg .= '<br><br>If the above link is not working, please go through the following url for payment. <br><br>' . $OrderMasterNew->offline_long_url;
                    $extraMsg .= '<br><br><strong>Note: Please complete the payment as soon as possible.<br>The provisional invoice for your booking is as follows.</strong><br><br><br><br><br><br>';

                    $Message = $extraMsg . $Message;
                    $Subject = 'Payment link for - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                    $OrderMasterNew->invoice = $Message;
                }

                $Message .= '<div style="margin-top:30px;text-align:center;"><p style="font-family: Segoe UI;color:#333;">Feel free to <a href="https://www.bookodisha.com/tourism/contact">contact us</a> for any further questions or clarifications</p><p style="font-family: Segoe UI;color:#333;"><b>bookodisha.com support team</b></p><p style="font-family: Segoe UI;font-size:11px;color:#999;margin: 0px !important; ">Please do not reply to this message. This email address is automated for delivering outbound messages.<br> Please check the web site for more information&nbsp;<a href="https://www.bookodisha.com/" target="_blank">www.bookodisha.com</a> <br>Copyright &copy; 2022 Odisha Tourism. All rights reserved. <br /> <span style="font-size:16px;"> Powered by&nbsp;&nbsp;&copy;2022-2023&nbsp;<b>Privacy Policy</b><b>&nbsp;</b><b>|&nbsp;</b><b>Odisha Tourism Support</b></span></p><p>&nbsp;</p></div>';
                //                $admin = User::where('role', 1)->first();
                $receipent = [$Vendor->email];
                $service_mail = $MasterHotel->contact_email;
                if (!empty($MasterHotel->additional_email)) {
                    $service_mail = !empty($service_mail) ? $service_mail .','. $MasterHotel->additional_email : $MasterHotel->additional_email;
                }
                if (!empty($service_mail) && $OrderMasterNew->vendor_id != 3) {
                    $receipent = array_merge($receipent, explode(',', $service_mail));
                }
                if (Auth::user()->user_role == 'agent_staff') {
                    try {
                        Mail::to($receipent)
                            ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                    }
                    catch(\Exception $e) {}
                } else {
                    try {
                        Mail::to($OrderMasterNew->customer_email)
                            ->bcc($receipent)
                            ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                    }
                    catch(\Exception $e) {}
                }
            }
            $OrderMasterNew->save();
            // parent::updateMmtInventory($OrderMasterNew->vendor_id, $OrderMasterNew->service_name_id);
            Session::flash('success', 'Order created successfully.');
            return Redirect::to('offline-order');
        } else {
            Session::flash('success', 'Unable to create order.');
            return Redirect::to('offline-order');
        }
    }

    public function createBlockedHotelOrder(Request $request)
    {
        if (!(parent::checkWritePrivilege(29))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        //        echo "<pre>";print_r($request->all());exit;
        $BookStatus = 1;
        $service = explode('~', $request->service_name_id);
        $check_date = explode(' - ', $request->check_date);
        $chko_date = ($check_date[0] == $check_date[1]) ? date("Y-m-d", strtotime($check_date[1])) : date("Y-m-d", strtotime($check_date[1]  . '-1 days'));
        // $BlockedHotel = BlockedHotel::where('hotel_id', $service[1])
        //     ->whereBetween('block_date', [date("Y-m-d", strtotime($check_date[0])), $chko_date])
        //     ->get()->toArray();
        // if (!empty($BlockedHotel)) {
        //     Session::flash('success', 'The hotel is blocked. Please change date and try again.');
        //     return Redirect::to('offline-order');
        // }
        $state = !empty($request->customer_state) ? explode('~', $request->customer_state) : [];
        $country = !empty($request->customer_country) ? explode('~', $request->customer_country) : [];
        if ($check_date[0] == $check_date[1]) {
            $days = 1;
        } else {
            $difference = strtotime($check_date[1]) - strtotime($check_date[0]);
            $days = round($difference / (60 * 60 * 24));
        }
        $room_details = json_decode($request->room_details, 1);
        $available_rooms = array();
        $BlockedHotel = BlockedHotel::where('hotel_id', $service[1])
            ->whereBetween('block_date', [date("Y-m-d", strtotime($check_date[0])), $chko_date])
            ->pluck('rooms')->toArray();
        $BlockedRooms = array();
        if (!empty($BlockedHotel)) {
            $BlockedRoomsStr = implode(",", $BlockedHotel);
            $BlockedRooms = explode(",", $BlockedRoomsStr);
            $BlockedRooms = array_unique($BlockedRooms);
        }
        for ($i = 0; $i < $days; $i++) {
            $checkDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . $i . ' days'));
            foreach ($room_details as $value) {
                if (!empty($BlockedRooms) && in_array($value['id'], $BlockedRooms)) {
                    $BookStatus = 0;
                }
                $MasterInventory = MasterInventory::where(['date' => $checkDate, 'room_id' => $value['id']])->first();
                $total_available = !empty($MasterInventory) ? $MasterInventory->total_blocked : 0;
                if (array_key_exists($checkDate, $available_rooms) && array_key_exists($value['id'], $available_rooms[$checkDate])) {
                    $available_rooms[$checkDate][$value['id']]['available'] = $total_available;
                    $available_rooms[$checkDate][$value['id']]['request'] += 1;
                } else {
                    $available_rooms[$checkDate] = array($value['id'] => ['available' => $total_available, 'request' => 1]);
                }
            }
        }
        foreach ($available_rooms as $dates) {
            foreach ($dates as $rooms) {
                if ($rooms['available'] < $rooms['request']) {
                    $BookStatus = 0;
                    break 2;
                }
            }
        }
        if ($BookStatus == 0) {
            Session::flash('failure', 'Sorry!, the rooms you have selected not available. Please change date and try again.');
            return Redirect::to('offline-order');
        }

        $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $VendorData = User::find($vendor_id);

        $lastIdData = OrderMaster::orderBy('id', 'desc')->first();
        $lastId = !empty($lastIdData) ? $lastIdData->id + 1 : 1;
        $booking_id = 'OT-' . time() . '-' . $vendor_id . '-' . $lastId;


        $MasterHotel = MasterHotel::find($service[1]);

        $userId = null;
        if ((Auth::user()->user_role == 'agent_staff')) {
            $userId = Auth::user()->id;
        } else {
            $UserDetails = User::where('email', $request->customer_email)->orWhere('phone', $request->customer_phone)->first();
            if (!empty($UserDetails)) {
                $userId = $UserDetails->id;
            } else {
                $NewUser = new User([
                    'email' => $request->customer_email,
                    'password' => bcrypt(rand(10000000, 99999999)),
                    'first_name' => $request->customer_name,
                    'phone' => $request->customer_phone,
                    'pincode' => $request->zipcode,
                    'address' => $request->customer_address1,
                    'address2' => $request->address2,
                    'country' => !empty($country) ? $country[1] : null,
                    'state' => !empty($state) ? $state[1] : null,
                    'city' => $request->customer_city,
                    'vendor_id' => 0,
                    'role' => 4,
                    'access_type' => 'customer',
                    'login_type' => 'email',
                    'status' => 1,
                    'create_account_approval' => 0
                ]);
                if ($NewUser->save()) {
                    $userId = $NewUser->id;
                }
            }
        }
        $cart_details = json_decode($request->cart_details, 1);
        $room_data = array();
        $rooms_array = array();
        foreach ($cart_details as $value) {
            $room_data[$value['roomId']] = array('room_name' => $value['roomName'], 'quantity' => count($value['guestData']));
            array_push($rooms_array, $value['roomId']);
        }
        $total_room_category = count($cart_details);
        $room_slug = implode('~', $rooms_array);

        //        $difference = strtotime($check_date[1]) - strtotime($check_date[0]);
        //        $days = round($difference / (60 * 60 * 24));
        $room_details = json_decode($request->room_details, 1);
        $extra_guests = $extra_guest_price = 0;
        foreach ($room_details as $value) {
            $extra_guests += $value['extra_bed'];
            $extra_guest_price += $value['extra_bed'] * $value['extra_bed_price'] * $days;
        }
        $invoice_id = '';
        $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))->where('service_type', 'hotel')->where('status', '!=', 'partially-cancelled')->first();
        if ($LastOrder->totOrder > 0) {
            $LastInvoiceId = (int)$LastOrder->totOrder + 1;
            $invoice_id = date('dmY') . 'H00' . $LastInvoiceId;
        } else {
            $invoice_id = date('dmY') . 'H001';
        }
        $status = (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) ? 'completed' : 'pending';
        $payment_status = (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) ? 'success' : 'pending';
        $payment_method = (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) ? $request->payment_gateway : '';
        $Paytm_Mid = '';
        $split_status = 0;
        if ($request->payment_gateway == 'paytm') {
            $Paytm_Mid = $MasterHotel->paytm_mid;
            $split_status = 1;
        } elseif ($request->payment_gateway == 'hdfc') {
            $Paytm_Mid = $MasterHotel->hdfc_mid;
            $split_status = 0;
        }
        $admin_amount = $vendor_amount = 0;
        if (!empty($vendorData)) {
            $admin_percent = $vendorData->admin_commission;
            if (!empty($Paytm_Mid) && $admin_percent > 0) {
                $vendor_amount = $request->total_order_price - ceil($request->total_order_price * ($admin_percent / 100));
                $admin_amount = $request->total_order_price - $vendor_amount;
            } else {
                $admin_amount = $request->total_order_price;
                $vendor_amount = 0;
            }
        }
        $order_type = (Auth::user()->user_role == 'agent_staff') ? Auth::user()->first_name : 'offline';
        $invoice_serial = '';
        // if ($request->payment_gateway == 'cash') {
        //     if ($vendor_id == 3) {
        //         $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
        //                     ->where(['service_type' => 'hotel', 'vendor_id' => 3, 'payment_status' => 'success'])
        //                     ->whereRaw("(status = 'cancelled' OR status = 'completed')")
        //                     ->first();
        //         if ($LastOrder->totOrder > 0) {
        //             $LastInvoiceId = (int)$LastOrder->totOrder + 1;
        //             $invoice_serial = $MasterHotel->serial_prefix .'00'. $LastInvoiceId;
        //         } else {
        //             $invoice_serial = $MasterHotel->serial_prefix .'001';
        //         }
        //     }
        // }

        $OrderMaster = new OrderMaster([
            'order_id' => $booking_id,
            'invoice_id' => $invoice_id,
            'invoice_serial' => $invoice_serial,
            'vendor_id' => $vendor_id,
            'vendor_name' => $VendorData->company,
            'order_type' => $order_type,
            'customer_id' => $userId,
            'customer_name' => trim($request->customer_name),
            'customer_email' => trim($request->customer_email),
            'customer_phone' => trim($request->customer_phone),
            'customer_address1' => parent::cleanString(trim($request->customer_address1)),
            'customer_city' => parent::cleanString(trim($request->customer_city)),
            'customer_state' => !empty($state) ? parent::cleanString(trim($state[0])) : '',
            'customer_zipcode' => trim($request->customer_zipcode),
            'gst_regd_no' => trim($request->gst_regd_no),
            'gst_company_name' => trim($request->gst_company_name),
            'gst_company_address' => trim($request->gst_company_address),
            'customer_country' => !empty($country) ? parent::cleanString(trim($country[0])) : '',
            'book_naration' => addslashes(trim($request->book_naration)),
            'service_type' => 'hotel',
            'service_name' => $service[0],
            'service_name_id' => $service[1],
            'service_city' => $request->service_city,
            'start_date' => date("Y-m-d", strtotime($check_date[0])),
            'end_date' => date("Y-m-d", strtotime($check_date[1])),
            'room_request' => $request->room_details,
            'room_details' => json_encode($room_data),
            'room_slug' => $room_slug,
            'start_time' => $MasterHotel->check_in_time,
            'end_time' => $MasterHotel->check_out_time,
            'total_room_category' => $total_room_category,
            'total_rooms' => $request->total_rooms,
            'total_guests' => $request->total_adult + $request->total_child,
            'total_adults' => $request->total_adult,
            'total_child' => $request->total_child,
            'extra_guests' => $extra_guests,
            'extra_person_price' => $extra_guest_price,
            'total_service_price' => $request->total_room_price,
            'sub_total_price' => $request->sub_total_price,
            'coupon_name' => $request->coupon_name,
            'coupon_code' => $request->coupon_code,
            'coupon_amount' => $request->coupon_amount,
            'tax_percentage' => ($request->tax_amount > 0) ? $request->tax_percentage : 0,
            'tax_amount' => $request->tax_amount,
            'service_charge' => $request->service_charge,
            'total_order_price' => $request->total_order_price,
            'status' => $status,
            'payment_gateway' => $request->payment_gateway,
            'payment_method' => $payment_method,
            'payment_status' => $payment_status,
            'split_initiate_status' => $split_status,
            'admin_amount' => $admin_amount,
            'vendor_amount' => $vendor_amount,
            'book_from' => $request->book_from,
            'request_from' => 'web'
        ]);
        //        echo "<pre>";print_r($OrderMaster);exit;
        if ($OrderMaster->save()) {
            $OrderMasterId = $OrderMaster->id;
            $OrderMasterNew = OrderMaster::find($OrderMasterId);
            $OrderDetailsData = array();
            $count = 0;
            $room_no = 1;

            if (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) {
                // Generate Qr Code
                require_once public_path('QrCode/generateQrCode.php');
                $QrCodeData = array(
                    'invoiceId' => $OrderMasterNew->invoice_id,
                    'orderId' => $OrderMasterNew->order_id,
                    'txnId' => $OrderMasterNew->transaction_id,
                    'serviceType' => $OrderMasterNew->service_type,
                );
                $QrCode = generateQrCode(json_encode($QrCodeData));
                $OrderMasterNew->qr_code = $QrCode;
                $OrderMasterNew->qr_verified = 0;
                $invoice_serial = '';
                if (date("Y-m-d", strtotime($OrderMasterNew->created_at)) >= "2023-04-01" && $OrderMasterNew->vendor_id == 1) {
                // if ($OrderMasterNew->vendor_id == 3) {
                    // $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
                    //             ->where(['service_type' => 'hotel', 'vendor_id' => 3, 'payment_status' => 'success'])
                    //             ->where('status', '!=', 'partially-cancelled')
                    //             ->where('order_type', '!=', 'online')
                    //             ->first();
                    // if ($LastOrder->totOrder > 0) {
                    //     $LastInvoiceId = (int)$LastOrder->totOrder;
                    //     $invoice_serial = 'C00'. $LastInvoiceId;
                    // } else {
                    //     $invoice_serial = 'C001';
                    // }
                    $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
                                ->where(['service_type' => 'hotel', 'service_name_id' => $OrderMasterNew->service_name_id, 'payment_status' => 'success'])
                                ->where('status', '!=', 'partially-cancelled')
                                ->where('created_at', '>=', date("Y-m-d", strtotime("2023-04-01")))
                                ->first();
                    if ($LastOrder->totOrder > 0) {
                        $LastInvoiceId = (int)$LastOrder->totOrder;
                        $invoice_serial = $MasterHotel->serial_prefix .'0'. $LastInvoiceId;
                    } else {
                        $invoice_serial = $MasterHotel->serial_prefix .'01';
                    }
                    OrderMaster::find($OrderMasterNew->id)->update(['invoice_serial' => $invoice_serial]);
                    $OrderMasterNew->invoice_serial = $invoice_serial;
                } elseif ($OrderMasterNew->vendor_id == 3) {
                    $LastOrder = OrderMaster::select(DB::raw('count(id) as totOrder'))
                                ->where(['service_type' => 'hotel', 'service_name_id' => $OrderMasterNew->service_name_id, 'payment_status' => 'success'])
                                ->where('status', '!=', 'partially-cancelled')
                                ->where('created_at', '>=', date("Y-m-d", strtotime("2023-09-14")))
                                ->first();
                    if ($LastOrder->totOrder > 0) {
                        $LastInvoiceId = (int)$LastOrder->totOrder;
                        $invoice_serial = $MasterHotel->serial_prefix .'0'. $LastInvoiceId;
                    } else {
                        $invoice_serial = $MasterHotel->serial_prefix .'01';
                    }
                    OrderMaster::find($OrderMasterNew->id)->update(['invoice_serial' => $invoice_serial]);
                    $OrderMasterNew->invoice_serial = $invoice_serial;
                }
            }

            $Pricing_data = json_decode($request->pricing_details, 1);
            $OrderLogData = array();
            //            $GSTData = GstDetail::select(DB::raw('sum(value) AS totTaxPercent'))->first();
            if ($MasterHotel->gst_applicable == 1) {
                $GstTable = GstTable::where(['vendor_id' => $MasterHotel->vender_id, 'service_type' => 'hotel'])
                    ->orderBy('min_amount', 'asc')
                    ->pluck('gst', 'min_amount')->toArray();
                $GstDetails = array();
                if (!empty($GstTable)) {
                    foreach ($GstTable as $k => $gst) {
                        $GstDetails[$k] = json_decode($gst, 1);
                    }
                } else {
                    $GstDetails[0] = $GSTData;
                }
                $GstMin = array_keys($GstDetails);
            }
            $GstShowData = $tax_array = array();
            $total_gst = $total_coupon_amt = $SubTotal = 0;

            require_once public_path('paytm_lib/config_paytm.php');
            if ($request->payment_gateway == 'hdfc') {
                $PropertyAccount = PropertyAccount::where(['service_type' => $OrderMasterNew->service_type, 'service_id' => $OrderMasterNew->service_name_id])->first();
                if (!empty($PropertyAccount) && PAYTM_ENVIRONMENT == 'PROD') {
                    $HDFC_KEY = $PropertyAccount->hdfc_key;
                    $HDFC_SALT = $PropertyAccount->hdfc_salt;
                    $MERCHANT_ID = $PropertyAccount->hdfc_mid;
                }
                $txn_id = "TXN" . time() . rand(10000, 99999999);

                $command = "create_invoice";
                $var1_arr = array(
                    'amount' => $OrderMasterNew->total_order_price,
                    'txnid' => $txn_id,
                    'productinfo' => parent::cleanString($OrderMasterNew->service_name),
                    'firstname' => $OrderMasterNew->customer_name,
                    'email' => $OrderMasterNew->customer_email,
                    'phone' => $OrderMasterNew->customer_phone,
                    'address1' => parent::cleanString($OrderMasterNew->customer_address1),
                    'city' => parent::cleanString($OrderMasterNew->customer_city),
                    'state' => parent::cleanString($OrderMasterNew->customer_state),
                    'country' => parent::cleanString($OrderMasterNew->customer_country),
                    'zipcode' => $OrderMasterNew->customer_zipcode,
                    'validation_period' => 30,
                    'send_email_now' => '1',
                    'send_sms' => '1',
                    'time_unit' => 'M'
                );
                $var1 = json_encode($var1_arr);
                $hash_str = $HDFC_KEY . '|' . $command . '|' . $var1 . '|' . $HDFC_SALT;
                $hash = strtolower(hash('sha512', $hash_str));
                $r = array('key' => $HDFC_KEY, 'hash' => $hash, 'command' => $command, 'var1' => $var1);
                $qs = http_build_query($r);
                $wsUrl = VERIFY_URL;

                $c = curl_init();
                curl_setopt($c, CURLOPT_URL, $wsUrl);
                curl_setopt($c, CURLOPT_POST, 1);
                curl_setopt($c, CURLOPT_POSTFIELDS, $qs);
                curl_setopt($c, CURLOPT_CONNECTTIMEOUT, 30);
                curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
                curl_setopt($c, CURLOPT_SSL_VERIFYHOST, 0);
                curl_setopt($c, CURLOPT_SSL_VERIFYPEER, 0);
                $o = curl_exec($c);
                // if (curl_errno($c)) {
                //     $sad = curl_error($c);
                //     throw new Exception($sad);
                // }
                curl_close($c);
                $verify_response = json_decode($o, true);
                if (isset($verify_response['Status']) && $verify_response['Status'] == 'Success' && !empty($verify_response['URL'])) {
                    $link_expiry = date("Y-m-d H:i:s", strtotime('+30 minutes'));
                    $PaymentHistory = new PaymentHistory([
                        'order_id' => $OrderMasterNew->order_id,
                        'vendor_id' => $OrderMasterNew->vendor_id,
                        'user_id' => $OrderMasterNew->customer_id,
                        'payment_method' => 'hdfc',
                        'transaction_id' => $txn_id,
                        'amount' => $OrderMasterNew->total_order_price,
                        'product_info' => parent::cleanString($OrderMasterNew->service_name),
                        'first_name' => $OrderMasterNew->customer_name,
                        'email' => $OrderMasterNew->customer_email,
                        'phone' => $OrderMasterNew->customer_phone,
                        'address1' => parent::cleanString($OrderMasterNew->customer_address1),
                        'city' => parent::cleanString($OrderMasterNew->customer_city),
                        'state' => parent::cleanString($OrderMasterNew->customer_state),
                        'country' => parent::cleanString($OrderMasterNew->customer_country),
                        'zipcode' => $OrderMasterNew->customer_zipcode,
                        'udf1' => $OrderMasterNew->invoice_id,
                        'udf2' => $OrderMasterNew->vendor_id,
                        'udf3' => $OrderMasterNew->vendor_name,
                        'udf4' => $OrderMasterNew->service_type,
                        'status' => 'pending'
                    ]);
                    $PaymentHistory->save();
                    $payment_id = $PaymentHistory->id;

                    $OrderMasterNew->offline_short_url = $verify_response['URL'];
                    $OrderMasterNew->offline_long_url = $verify_response['URL'];
                    $OrderMasterNew->offline_link_expiry = $link_expiry;
                    $OrderMasterNew->payment_id = $payment_id;
                    $OrderMasterNew->transaction_id = $txn_id;
                    $OrderMasterNew->hdfc_key = $HDFC_KEY;
                    $OrderMasterNew->hdfc_salt = $HDFC_SALT;
                    $OrderMasterNew->paytm_mid = $MERCHANT_ID;
                } else {
                    OrderMaster::find($OrderMasterId)->delete();
                    Session::flash('failure', "Sorry!, Could not able to place order due to some technical issue in generating payment link. Please try again after some time.");
                    return Redirect::to('offline-order')->with('datahdfc', $verify_response);
                }
            }

            foreach ($room_details as $value) {
                $HotelRoom = HotelRoom::find($value['id']);
                $countr = 0;
                for ($i = 0; $i < $days; $i++) {
                    $checkInDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . $i . ' days'));
                    $checkOutDate = date("Y-m-d", strtotime($check_date[0] . ' + ' . ($i + 1) . ' days'));
                    if ($check_date[0] == $check_date[1]) {
                        $checkOutDate = $checkInDate;
                    }
                    $is_seasonal_added = ($Pricing_data[$value['id']][$checkInDate]['actual_price'] != $Pricing_data[$value['id']][$checkInDate]['price']) ? 1 : 0;
                    $seasonal_price = $Pricing_data[$value['id']][$checkInDate]['offer_value'];
                    $extra_bed_price = floatval($value['extra_bed_price']);
                    $total_extra_bed_price = $value['extra_bed'] * floatval($value['extra_bed_price']);

                    $unit_total_price = $Pricing_data[$value['id']][$checkInDate]['actual_price'] + $total_extra_bed_price;
                    $seasonal_type = 'none';
                    if ($Pricing_data[$value['id']][$checkInDate]['actual_price'] > $Pricing_data[$value['id']][$checkInDate]['price']) {
                        $unit_total_price -= $seasonal_price;
                        $seasonal_type = 'minus';
                    } elseif ($Pricing_data[$value['id']][$checkInDate]['actual_price'] < $Pricing_data[$value['id']][$checkInDate]['price']) {
                        $unit_total_price += $seasonal_price;
                        $seasonal_type = 'plus';
                    }
                    $only_room_price = $Pricing_data[$value['id']][$checkInDate]['price'];
                    $room_price = ($Pricing_data[$value['id']][$checkInDate]['price'] + $total_extra_bed_price);
                    $coupon_amt = $only_room_price * ($request->coupon_percent / 100);
                    $price = $room_price - $coupon_amt;

                    $unit_tax_amount = 0;
                    $room_total_price = $unit_total_price;
                    $tax_percent = $tax_amount = 0;
                    //                    if (($Pricing_data[$value['id']][$checkInDate]['price'] * $days) > 1000  && $MasterHotel->gst_applicable == 1) {
                    //                        $unit_tax_amount = $Pricing_data[$value['id']][$checkInDate]['price'] * ($GSTData->totTaxPercent/100);
                    //                        $room_total_price += $unit_tax_amount;
                    //                    }
                    if ($MasterHotel->gst_applicable == 1) {
                        $filter_res = array_filter($GstMin, function ($n) use ($price) {
                            return $n <= $price;
                        });
                        if (!empty($filter_res)) {
                            $tempr = $GstDetails[end($filter_res)];
                            foreach ($tempr as $g_name => $g_val) {
                                $tax_percent += $g_val;
                                $tax_amount += $price * ($g_val / 100);
                            }
                        }
                    }
                    $room_total_price = ceil($price + $tax_amount);

                    $OrderDetailsData[$count] = [
                        'order_id' => $booking_id,
                        'order_master_id' => $OrderMasterId,
                        'service_type' => 'hotel',
                        'service_name' => $service[0],
                        'service_name_id' => $service[1],
                        'service_city' => $request->service_city,
                        'start_date' => $checkInDate,
                        'end_date' => $checkOutDate,
                        'start_time' => $MasterHotel->check_in_time,
                        'end_time' => $MasterHotel->check_out_time,
                        'room_number' => $room_no,
                        'service_item_id' => $value['id'],
                        'service_item_name' => $HotelRoom->title,
                        'service_item_price' => $Pricing_data[$value['id']][$checkInDate]['actual_price'],
                        'total_guests' => $value['adult'] + $value['child'],
                        'total_adult' => $value['adult'],
                        'total_child' => $value['child'],
                        'extra_bed' => $value['extra_bed'],
                        'extra_bed_price' => $extra_bed_price,
                        'total_extrabed_price' => $total_extra_bed_price,
                        'is_seasonal_added' => $is_seasonal_added,
                        'seasonal_type' => $seasonal_type,
                        'seasonal_price' => $seasonal_price,
                        'unit_total_price' => $unit_total_price,
                        'coupon_amount' => ceil($coupon_amt),
                        'service_item_quantity' => 1,
                        'tax_percentage' => round($tax_percent, 2),
                        'tax_amount' => ceil($tax_amount),
                        'total_room_price' => $room_total_price,
                        'status' => $status
                    ];
                    $MasterInventory = MasterInventory::where(['hotel_id' => $service[1], 'room_id' => $value['id'], 'date' => $checkInDate])->first();
                    if (!empty($MasterInventory)) {
                        //                        if ($MasterInventory->total_available == 0) {
                        //                            OrderMaster::find($OrderMasterId)->delete();
                        //                            Session::flash('success', "Sorry!, the rooms you have selected not available. Please change date and try again.");
                        //                            return Redirect::to('offline-order');
                        //                        } else {
                        $MasterInventory->total_blocked -= 1;
                        $MasterInventory->total_booked += 1;
                        if ($status == 'completed') {
                            $MasterInventory->total_offline_completed += 1;
                        } else {
                            $MasterInventory->total_offline_pending += 1;
                        }
                        $MasterInventory->save();
                        //                        }
                    }
                    if (array_key_exists(($countr), $OrderLogData) && $OrderLogData[$countr]['room_id'] == $value['id'] && $OrderLogData[$countr]['date'] == $checkInDate) {
                        $OrderLogData[$countr]['total_booked'] += 1;
                    } else {
                        $OrderLogData[$count] = [
                            'vendor_id' => $request->vendor_id,
                            'order_id' => $booking_id,
                            'service_id' => $service[1],
                            'room_id' => $value['id'],
                            'date' => $checkInDate,
                            'total_booked' => 1,
                            'created_by' => Auth::user()->id
                        ];
                    }
                    $count++;
                    $countr++;
                }
                $room_no++;
            }
            OrderLog::insert($OrderLogData);
            OrderDetail::insert($OrderDetailsData);
            if (!empty($request->coupon_code)) {
                $Coupon = Coupon::where('coupon_code', $request->coupon_code)->first();
                if (!empty($Coupon)) {
                    $Coupon->already_used = $Coupon->already_used + 1;
                    $Coupon->save();
                }
            }
            $Vendor = User::find($OrderMasterNew->vendor_id);
            $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
            if (!empty($HotelInvoice)) {
                $Subject = $HotelInvoice->subject . ' - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                $room_html = '';
                $room_details = json_decode($OrderMasterNew->room_details, 1);
                foreach ($room_details as $value) {
                    $room_html .= $value['quantity'] . ' ' . $value['room_name'] . ', ';
                }
                $room_html = trim($room_html, ', ');
                $check_date = date("d M Y", strtotime($OrderMasterNew->start_date)) . ' - ' . date("d M Y", strtotime($OrderMasterNew->end_date));
                $Coupon_percent = $sgst = $cgst = 0;
                $difference = strtotime(date("Y-m-d", strtotime($OrderMasterNew->end_date))) - strtotime(date("Y-m-d", strtotime($OrderMasterNew->start_date)));
                $totalNight = floor($difference / (60 * 60 * 24));
                $totalNight = ($totalNight == 0) ? 1 : $totalNight;

                $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                $hotelRegdCompany = (!empty($MasterHotel->gst_legal_name)) ? $MasterHotel->gst_legal_name : 'N/A';
                $customerGSTNo = (!empty($OrderMasterNew->gst_regd_no)) ? '<u><b>GSTN No: '. $OrderMasterNew->gst_regd_no .'</b></u>' : '';
                $customerGSTCompany = (!empty($OrderMasterNew->gst_company_name)) ? '<u><b>Company Name: '. $OrderMasterNew->gst_company_name .'</b></u>' : '';

                $txn_id = !empty($OrderMasterNew->transaction_id) ? $OrderMasterNew->transaction_id : 'N/A';

                $OrderDeatil = OrderDetail::select('service_item_name', DB::raw('count(service_item_id) as totalRoom'), DB::raw('sum(service_item_id) as totQty'), DB::raw('sum(unit_total_price - total_extrabed_price) as totalRoomPrice'), DB::raw('sum(total_extrabed_price) as totextraBedPrice'), DB::raw('sum(extra_bed) as extraBed'))
                    ->where('order_master_id', $OrderMasterNew->id)
                    ->groupBy('service_item_id')
                    ->get();
                $room_pricing = '';
                foreach ($OrderDeatil as $value) {
                    $rate = $value->totalRoomPrice / $value->totalRoom;
                    $roomQty = $value->totalRoom / $totalNight;
                    $extraPerson = $value->extraBed / $totalNight;

                    $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $OrderMasterNew->invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $OrderMasterNew->service_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->service_item_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totalRoomPrice, 2) . '</td></tr>';
                    if ($value->extraBed > 0) {
                        $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person (' . $extraPerson . ')</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice / $value->extraBed, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice, 2) . '</td></tr>';
                    }
                }
                $discount = !empty($OrderMasterNew->coupon_amount) ? number_format($OrderMasterNew->coupon_amount, 2) : '0.00';
                $tspinword = parent::AmountInWords($OrderMasterNew->total_service_price);
                $payment_method = ($OrderMasterNew->payment_method == 'credit') ? 'N/A' : strtoupper($OrderMasterNew->payment_method);

                $customer_address = $OrderMasterNew->customer_address1;
                $customer_address .= !empty($OrderMasterNew->customer_city) ? ',<br>'. $OrderMasterNew->customer_city : '';
                $customer_address .= !empty($OrderMasterNew->customer_state) ? ',<br>'. $OrderMasterNew->customer_state : '';
                $customer_address .= !empty($OrderMasterNew->customer_country) ? ',<br>'. $OrderMasterNew->customer_country : '';
                $customer_address .= !empty($OrderMasterNew->customer_zipcode) ? ', '. $OrderMasterNew->customer_zipcode : '';

                $Message = str_replace(
                    array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~usergstno~", "~usergstcompany~", "~hoteladdress~", "~hotelemail~", "~hotelgst~", "~hotelgstcompany~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~", "~tspinword~", "~payuid~"),
                    array($this->site, $OrderMasterNew->customer_name, $OrderMasterNew->customer_phone, $OrderMasterNew->customer_email, $customer_address, $customerGSTNo, $customerGSTCompany, $MasterHotel->real_address, $MasterHotel->contact_email, $hotelGSTNo, $hotelRegdCompany, $this->site . $Vendor->photo, date("d M Y h:i a", strtotime($OrderMasterNew->created_at)) .'<br><b>'. $invoice_serial .'</b>', $room_pricing, number_format($OrderMasterNew->total_service_price, 2), $discount, number_format($OrderMasterNew->sub_total_price, 2), number_format($OrderMasterNew->tax_amount, 2), number_format($OrderMasterNew->total_order_price, 2), $payment_method, $txn_id, $OrderMasterNew->coupon_name, $tspinword, 'N/A'),
                    $HotelInvoice->source
                );

                if (Auth::user()->user_role == 'agent_staff') {
                    $Subject = Auth::user()->first_name .' - '. $HotelInvoice->subject . ' - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                    $Message = str_replace('Disclaimer: This is an electronically generated invoice, hence does not require a signature.', 'Naration: '. $OrderMasterNew->book_naration, $Message);
                }
                $maplocation = 'https://maps.google.com/maps?q=loc:'. $MasterHotel->map_lat .','. $MasterHotel->map_lng;
                $mapImage = $this->site . 'images/frontend/MAP.jpg';

                if (in_array($request->payment_gateway, ['cash', 'credit', 'upi', 'card'])) {
                    $ConfirmTemplate = EmailTemplate::where('ref_code', 'hotelConfirmMail')->first();
                    if (!empty($ConfirmTemplate)) {
                        $SubjConfirm = $ConfirmTemplate->subject . ' - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                        $guest_html = ($OrderMasterNew->total_child > 0) ? '<strong>Adult: </strong>'. $OrderMasterNew->total_adults .', <strong>Child (Age 6y and below): </strong>'. $OrderMasterNew->total_child : '<strong>Adult:</strong>'. $OrderMasterNew->total_adults;
                        $msg = str_replace(
                            array("~vendorLogo~", "~username~", "~hotelname~", "~checkindate~", "~checkintime~", "~checkoutdate~", "~checkouttime~", "~nights~", "~totalguest~", "~roomdetails~", "~ordertotal~", "~txnid~", "~paymentmethod~", "~termsconditions~", "~hoteladdress~", "~invoiceid~", "~arrivaldetails~", "~maplocation~", "~mapimage~", "~managername~", "~contactno~"),
                            array($this->site . $Vendor->photo, $OrderMasterNew->customer_name, $OrderMasterNew->service_name, date("d M Y", strtotime($OrderMasterNew->start_date)), $MasterHotel->check_in_time, date("d M Y", strtotime($OrderMasterNew->end_date)), $MasterHotel->check_out_time, $totalNight, $guest_html, $room_html, $OrderMasterNew->total_order_price, $txn_id, strtoupper($OrderMasterNew->payment_gateway), $MasterHotel->terms_conditions, $MasterHotel->real_address, '<h3>'. $OrderMasterNew->service_name .'</h3><b>Booking ID : '. $OrderMasterNew->invoice_id .'</b>', "", $maplocation, $mapImage, $MasterHotel->manager_name, $MasterHotel->reception_contact),
                            $ConfirmTemplate->source
                        );
                        $OrderMasterNew->confimation_voucher = $msg;
                        $msg .= '<div style="margin-top:30px;text-align:center;"><p style="font-family: Segoe UI;color:#333;">Feel free to <a href="https://www.bookodisha.com/tourism/contact">contact us</a> for any further questions or clarifications</p><p style="font-family: Segoe UI;color:#333;"><b>bookodisha.com support team</b></p><p style="font-family: Segoe UI;font-size:11px;color:#999;margin: 0px !important; ">Please do not reply to this message. This email address is automated for delivering outbound messages.<br> Please check the web site for more information&nbsp;<a href="https://www.bookodisha.com/" target="_blank">www.bookodisha.com</a> <br>Copyright &copy; 2022 Odisha Tourism. All rights reserved. <br /> <span style="font-size:16px;"> Powered by&nbsp;&nbsp;&copy;2022-2023&nbsp;<b>Privacy Policy</b><b>&nbsp;</b><b>|&nbsp;</b><b>Odisha Tourism Support</b></span></p><p>&nbsp;</p></div>';

                        if ($OrderMasterNew->vendor_id == 3) {
                            try {
                                Mail::to($OrderMasterNew->customer_email)->bcc($MasterHotel->contact_email)->send(new \App\Mail\RegistrationMailUser($msg, $SubjConfirm));
                            }
                            catch(\Exception $e) {}

                        } else {
                            try {
                                Mail::to($OrderMasterNew->customer_email)->send(new \App\Mail\RegistrationMailUser($msg, $SubjConfirm));
                            }
                            catch(\Exception $e) {}
                        }

                        $sms_txt = $sms_txt_admin = $manager_contact = $reception_contact = '';
                        $SmsTemplate = SmsTemplate::where('ref_code', 'BookingConfirmUser')->first();
                        if (!empty($SmsTemplate)) {
                            $var3 = $var5 = $var7 = '';
                            $var1 = $OrderMasterNew->customer_name;
                            $var2 = $OrderMasterNew->invoice_id;
                            $var4 = $OrderMasterNew->service_name;
                            $var4 = (strlen($var4) > 30) ? substr(utf8_encode($var4), 0, 27) .'...' : $var4;
                            $var6 = "\n" . $OrderMasterNew->vendor_name;
                            $var8 = "\n\n";
                            $var3 = $OrderMasterNew->total_rooms . ' rooms at';
                            $var5 = date("d M Y", strtotime($OrderMasterNew->start_date)) . ' to ' . date("d M Y", strtotime($OrderMasterNew->end_date));
                            $manager_contact = $MasterHotel->contact_number;
                            $reception_contact = $MasterHotel->reception_contact;
                            $var7 = $MasterHotel->reception_contact;

                            $sms_txt = str_replace(array("~var1~", "~var2~", "~var3~", "~var4~", "~var5~", "~var6~", "~var7~", "~var8~"), array($var1, $var2, $var3, $var4, $var5, $var6, $var7, $var8), $SmsTemplate->source);
                            parent::sendSms($OrderMasterNew->customer_phone, $sms_txt, $SmsTemplate->templete_id);
                        }
                        $SmsTemplateAdmin = SmsTemplate::where('ref_code', 'BookingConfirmHotel')->first();
                        if (!empty($SmsTemplateAdmin)) {
                            $var1 = $OrderMasterNew->total_rooms . ' rooms';
                            $var2 = $OrderMasterNew->service_name;
                            $var2 = (strlen($var2) > 30) ? substr(utf8_encode($var2), 0, 27) .'...' : $var2;
                            $var3 = $OrderMasterNew->customer_name;
                            $var4 = ' ' . $OrderMasterNew->customer_phone;
                            $var5 = date("d M Y", strtotime($OrderMasterNew->start_date));
                            $var6 = date("d M Y", strtotime($OrderMasterNew->end_date));
                            $var7 = $OrderMasterNew->invoice_id;

                            $sms_txt_admin = str_replace(array("~var1~", "~var2~", "~var3~", "~var4~", "~var5~", "~var6~", "~var7~"), array($var1, $var2, $var3, $var4, $var5, $var6, $var7), $SmsTemplateAdmin->source);
                            $sms_recipient = array();

                            if (!empty($manager_contact))
                                array_push($sms_recipient, $manager_contact);
                            if (!empty($reception_contact))
                                array_push($sms_recipient, $reception_contact);
                            if (!empty($MasterHotel->additional_phone))
                                $sms_recipient = array_merge($sms_recipient, explode(",", $MasterHotel->additional_phone));
                            if (!empty($sms_recipient)) {
                                $to_sms = implode(',', array_slice($sms_recipient,0,3));
                                parent::sendSms($to_sms, $sms_txt_admin, $SmsTemplateAdmin->templete_id);
                            }
                        }
                        $OrderMasterNew->invoice = $Message;
                        $frontUrl = str_replace('/tourism/', '/', $this->frontendUrl);
                        $EmailBody = '<div style="display:flex;gap:10px;justify-content:space-between;"><p style="width:70%;">Dear '. $OrderMasterNew->customer_name .',<br><br> please <a href="'. $frontUrl . 'user/booking-history"><b>click here</b></a> to check booking details / cancel booking.<br>Please copy the following url and paste it in your browser if you are unable to click the link. <br><br>'. $frontUrl . 'user/booking-history </p><p style="text-align:right;"><a href="'. $maplocation .'" target="_blank"><img style="border:1px solid #000;padding:6px;border-radius:4px" width="80" height="80" src="'. $mapImage .'" alt=""></a></p></div>';
                        $Message = $EmailBody . $Message;
                    }
                } else {
                    $Message = str_replace('This is an electronically generated invoice, hence does not require a signature.', 'This is an estimated invoice for payment. You will get a confirmation voucher and invoice after payment.', $Message);

                    $extraMsg = 'Dear ' . $OrderMasterNew->customer_name . ',<br><br> Please <a href="' . $OrderMasterNew->offline_short_url . '"><strong>click here</strong></a> to complete the payment for booking ' . $OrderMasterNew->invoice_id . ' of amount Rs. ' . number_format($OrderMasterNew->total_order_price, 2);
                    $extraMsg .= '<br><br>If the above link is not working, please go through the following url for payment. <br><br>' . $OrderMasterNew->offline_long_url;
                    $extraMsg .= '<br><br><strong>Note: Please complete the payment as soon as possible.</strong><br><br>';

                    $Message = $extraMsg . $Message;
                    $Subject = 'Payment link for - ' . $OrderMasterNew->service_name . ' - Booking ID - ' . $OrderMasterNew->invoice_id;
                    $OrderMasterNew->invoice = $Message;
                }

                $Message .= '<div style="margin-top:30px;text-align:center;"><p style="font-family: Segoe UI;color:#333;">Feel free to <a href="https://www.bookodisha.com/tourism/contact">contact us</a> for any further questions or clarifications</p><p style="font-family: Segoe UI;color:#333;"><b>bookodisha.com support team</b></p><p style="font-family: Segoe UI;font-size:11px;color:#999;margin: 0px !important; ">Please do not reply to this message. This email address is automated for delivering outbound messages.<br> Please check the web site for more information&nbsp;<a href="https://www.bookodisha.com/" target="_blank">www.bookodisha.com</a> <br>Copyright &copy; 2022 Odisha Tourism. All rights reserved. <br /> <span style="font-size:16px;"> Powered by&nbsp;&nbsp;&copy;2022-2023&nbsp;<b>Privacy Policy</b><b>&nbsp;</b><b>|&nbsp;</b><b>Odisha Tourism Support</b></span></p><p>&nbsp;</p></div>';

                //                $admin = User::where('role', 1)->first();
                $receipent = [$Vendor->email];
                $service_mail = $MasterHotel->contact_email;
                if (!empty($MasterHotel->additional_email)) {
                    $service_mail = !empty($service_mail) ? $service_mail .','. $MasterHotel->additional_email : $MasterHotel->additional_email;
                }
                if (!empty($service_mail) && $OrderMasterNew->vendor_id != 3) {
                    $receipent = array_merge($receipent, explode(',', $service_mail));
                }
                if (Auth::user()->user_role == 'agent_staff') {
                    try {
                        Mail::to($receipent)
                            ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                    }
                    catch(\Exception $e) {}
                } else {
                    try {
                        Mail::to($OrderMasterNew->customer_email)
                            ->bcc($receipent)
                            ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                    }
                    catch(\Exception $e) {}
                }
            }
            $OrderMasterNew->save();
            // parent::updateMmtInventory($OrderMasterNew->vendor_id, $OrderMasterNew->service_name_id);
            Session::flash('success', 'Order created successfully.');
            return Redirect::to('offline-order');
        } else {
            Session::flash('success', 'Unable to create order.');
            return Redirect::to('offline-order');
        }
    }

    public function hotelEstimates()
    {
        if (!(parent::checkViewPrivilege(96))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $adminUser = (Auth::user()->role == 2) ? 1 : 0;
        //        $CityDetail = City::where(['state_id' => '4013'])->pluck('name', 'id')->toArray();
        $CityDetail = MasterHotel::select(DB::raw('DISTINCT(place) AS city'))->where('status', 'publish')->get()->pluck('city', 'city');
        $CountryData = Country::pluck('name', 'id');
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id');

        return view('hotels.hotel-estimate', compact('MasterHotel', 'CityDetail', 'CountryData', 'adminUser'));
    }

    public function getHotelEstimates(Request $request)
    {

        $aColumns = array('invoice_id', 'service_name', 'customer_name', 'created_at', 'room_details', 'start_date', 'total_order_price', 'invoice', 'customer_phone', 'id', 'end_date', 'customer_email');

        $sIndexColumn = "id";
        $sTable = "hotel_estimates";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY created_at DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vendor_condtition = $staff_condition = '';
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $vendor_condtition = ' AND vendor_id = ' . $vender_id;
            if ($vender_id == 3) {
                $vendor_condtition .= ' AND `created_at` > "'. $this->ecoStartDate .'" ';
            }
            if (Auth::user()->role == 3) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $staff_condition = ' AND service_name_id in (' . implode(',', $SubuserAccess) . ')';
                }
                if (Auth::user()->user_role == 'agent_staff') {
                    $staff_condition .= ' AND customer_id = "' . Auth::user()->id . '" ';
                }
            }
        }
        $sWhere = 'WHERE 1 ' . $vendor_condtition . ' AND service_type = "hotel" ' . $staff_condition;
        $searchColumns = array('service_name', 'invoice_id', 'transaction_id', 'order_type', 'created_at', 'start_date', 'end_date', 'service_name_id', 'payment_gateway', 'customer_id', 'request_from', 'book_from');
        if (!empty($_POST['searchValue1']) || !empty($_POST['searchValue2']) || (!empty($_POST['searchValue3']) && !empty($_POST['searchValue4'])) || (!empty($_POST['searchValue6']) && !empty($_POST['searchValue7']))) {
            $condition1 = $condition2 = $condition3 = $condition4 = $condition5 = $condition6 = $condition7 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                if ($_POST['searchValue1'] == 'all') {
                    $condition1 .= ' AND status != "partially-cancelled"';
                } else {
                    if ($_POST['searchValue1'] == 'cancelled') {
                        $condition1 .= ' AND ((status = "' . $_POST['searchValue1'] . '" OR status = "partially-cancelled") AND payment_status = "success")';
                    } else {
                        $condition1 .= ' AND status = "' . $_POST['searchValue1'] . '"';
                    }
                }
            }
            if (!empty($_POST['searchValue2'])) {
                $_POST['searchValue2'] = parent::cleanString($_POST['searchValue2']);
                $condition2 .= ' AND vendor_id = "' . $_POST['searchValue2'] . '"';
            }
            if (!empty($_POST['searchValue3']) && !empty($_POST['searchValue4'])) {
                if (in_array($_POST['searchValue3'], $searchColumns)) {
                    if ($_POST['searchValue3'] == 'created_at' || $_POST['searchValue3'] == 'start_date' || $_POST['searchValue3'] == 'end_date') {
                        $dates = explode(' - ', $_POST['searchValue4']);
                        $start = date('Y-m-d', strtotime($dates[0]));
                        $end = date('Y-m-d', strtotime($dates[1]));
                        $condition3 .= ' AND ' . $_POST['searchValue3'] . ' BETWEEN "' . $start . ' 00:00:00" AND "' . $end . ' 23:59:59"';
                    } else {
                        $condition3 .= ' AND ' . $_POST['searchValue3'] . ' LIKE "' . $_POST['searchValue4'] . '"';
                    }
                }
            }
            if (!empty($_POST['searchValue5'])) {
                $_POST['searchValue5'] = parent::cleanString($_POST['searchValue5']);
                $condition5 .= ' AND service_name_id = "' . $_POST['searchValue5'] . '"';
            }
            if (!empty($_POST['searchValue6']) && !empty($_POST['searchValue7'])) {
                $condition4 .= ' AND (room_slug like "%~' . $_POST['searchValue6'] . '~%" OR room_slug like "' . $_POST['searchValue6'] . '" OR room_slug like "%' . $_POST['searchValue6'] . '~%" OR room_slug like "%~' . $_POST['searchValue6'] . '%") AND  start_date <= "' . date("Y-m-d", strtotime($_POST['searchValue7'])) . '" AND end_date > "' . date("Y-m-d", strtotime($_POST['searchValue7'])) . '"';
            }
            if (!empty($_POST['searchValue7']) && !empty($_POST['searchValue8'])) {
                $_POST['searchValue8'] = parent::cleanString($_POST['searchValue8']);
                $condition4 .= ' AND service_name_id like "' . $_POST['searchValue8'] . '" AND  start_date <= "' . date("Y-m-d", strtotime($_POST['searchValue7'])) . '" AND end_date > "' . date("Y-m-d", strtotime($_POST['searchValue7'])) . '"';
            }
            if (!empty($_POST['searchValue9'])) {
                $_POST['searchValue9'] = parent::cleanString($_POST['searchValue9']);
                $condition6 .= ' AND order_type = "' . $_POST['searchValue9'] . '"';
            }
            if (!empty($_POST['searchValue10'])) {
                $_POST['searchValue10'] = parent::cleanString($_POST['searchValue10']);
                $condition7 .= ' AND payment_gateway = "' . $_POST['searchValue10'] . '"';
            }
            $sWhere .= $condition1 . $condition2 . $condition3 . $condition4 . $condition5 . $condition6 . $condition7;
        }

        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }
        //        echo $_POST['searchValue7'];exit;
        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $exQuery = "SELECT * FROM $sTable $sWhere $sOrder";
        $printQuery = $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM $sTable $sWhere $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();

            $date = 'Check-in : ' . date("M d Y", strtotime($aRow->start_date)) . '<br>Check-out : ' . date("M d Y", strtotime($aRow->end_date));

            $room_details = json_decode($aRow->room_request, 1);
            $rooms = '';
            foreach ($room_details as $room) {
                $rooms .= $room['quantity'] . ' ' . $room['name'] . ',';
            }
            $rooms = rtrim($rooms, ',');

            $row[] = $aRow->invoice_id;
            $row[] = $aRow->service_name;
            $row[] = $aRow->customer_name . '<br>'. $aRow->customer_email .'<br>'. $aRow->customer_phone;
            $row[] = date("M d Y H:i:s", strtotime($aRow->created_at));
            $row[] = wordwrap($rooms,30,"<br>\n");
            $row[] = $date;
            $row[] = $aRow->total_order_price;
            $row[] = '<a href="javascript:void(0)" class="btn btn-primary viewEstimate" data-id="'. $aRow->id .'">View Estimate</a>';
            // $row[] = '<div class="btn-group">
            //     <button aria-expanded="false" data-toggle="dropdown" class="btn btn-info btn-xs btn-outline dropdown-toggle waves-effect waves-light" type="button">Action <span class="caret"></span></button>
            //     <ul role="menu" class="dropdown-menu">
            //         <li><a href="javascript:void(0);" data-toggle="modal" data-target="#orderDetailsModal" class="order_details" data-id="' . $aRow->id . '">Order Details</a></li>
            //         <li><a href="javascript:void(0);" class="user_details" data-toggle="modal" data-target="#userDetailsModal" data-id="' . $aRow->id . '">User Details</a></li>
            //         <li><a href="javascript:void(0);" class="update_order" data-toggle="modal" data-target="#updateOrderModal" data-id="' . $aRow->id . '">Update Booking Details</a></li>
            //         ' . $cancel_option . $cancel_option_policy . $partial_cancel . '
            //     </ul>
            // </div>';
            $output['data'][] = $row;


        }
        $output['exportQuery'] = $exQuery;
        $output['printQuery'] = $printQuery;

        echo json_encode($output);
        exit;
    }

    public function createHotelEstimate()
    {
        if (!(parent::checkViewPrivilege(96))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $adminUser = (Auth::user()->role == 2) ? 1 : 0;
        //        $CityDetail = City::where(['state_id' => '4013'])->pluck('name', 'id')->toArray();
        $CityDetail = MasterHotel::select(DB::raw('DISTINCT(place) AS city'))->where('status', 'publish')->get()->pluck('city', 'city');
        $CountryData = Country::pluck('name', 'id');
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id');
        $account_name = $account_no = $account_ifsc = '';
        if ($vender_id == 3) {
            $account_name = 'OTDC LTD';
            $account_no = '50200063410951';
            $account_ifsc = 'HDFC0000122';
        }


        return view('hotels.create-hotel-estimate', compact('MasterHotel', 'CityDetail', 'CountryData', 'adminUser', 'account_name', 'account_no', 'account_ifsc'));
    }

    public function createHotelEstimateRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(96))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        // echo "<pre>";print_r($request->all());exit;
        $BookStatus = 1;
        $service = explode('~', $request->service_name_id);
        $check_date = explode(' - ', $request->check_date);
        $start_date =  $check_date[0];
        $end_date =  $check_date[1];

        $state = !empty($request->customer_state) ? explode('~', $request->customer_state) : [];
        $country = !empty($request->customer_country) ? explode('~', $request->customer_country) : [];
        if ($check_date[0] == $check_date[1]) {
            $days = 1;
        } else {
            $difference = strtotime($check_date[1]) - strtotime($check_date[0]);
            $days = round($difference / (60 * 60 * 24));
        }
        $room_details = json_decode($request->room_details, 1);

        $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $Vendor = User::find($vendor_id);

        $MasterHotel = MasterHotel::find($service[1]);

        $cart_details = json_decode($request->cart_details, 1);
        $room_data = array();
        $rooms_array = array();
        foreach ($cart_details as $value) {
            $room_data[$value['roomId']] = array('room_name' => $value['roomName'], 'quantity' => count($value['guestData']));
            array_push($rooms_array, $value['roomId']);
        }
        $total_room_category = count($cart_details);
        $room_slug = implode('~', $rooms_array);

        $room_details = json_decode($request->room_details, 1);
        $extra_guests = $extra_guest_price = 0;
        foreach ($room_details as $value) {
            $extra_guests += ($value['extra_bed'] * $value['quantity']);
            $extra_guest_price += ($value['extra_bed'] * $value['extra_bed_price'] * $days * $value['quantity']);
        }
        $invoice_id = '';
        $LastOrder = HotelEstimate::select(DB::raw('count(id) as totOrder'))->where('service_type', 'hotel')->where('service_category', 'room')->first();
        if ($LastOrder->totOrder > 0) {
            $LastInvoiceId = (int)$LastOrder->totOrder + 1;
            $invoice_id = date('dmy') . 'EB0' . $LastInvoiceId;
        } else {
            $invoice_id = date('dmy') . 'EB01';
        }
        $est_type = ($request->est_type == 'estimate') ? 'Estimate' : 'Bill';

        $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
        $Message = '';
        if (!empty($HotelInvoice)) {
            $check_date = date("d M Y", strtotime($check_date[0])) . ' - ' . date("d M Y", strtotime($check_date[1]));
            $Coupon_percent = $sgst = $cgst = 0;
            $totalNight = $days;
            $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
            $hotelRegdCompany = (!empty($MasterHotel->gst_legal_name)) ? $MasterHotel->gst_legal_name : 'N/A';
            $customerGSTNo = !empty($request->gst_regd_no) ? '<u><b>GSTN No: '. $request->gst_regd_no .'</b></u>' : '';
            $customerGSTCompany = !empty($request->gst_regd_no) ? '<u><b>Company Name: '. $request->gst_company_name .'</b></u>' : '';

            $room_pricing = '';
            foreach ($room_details as $value) {
                $roomQty = $value['quantity'];
                $rate = ($value['price'] / $totalNight) - ($value['extra_bed'] * $value['extra_bed_price']);
                $roomPrice = $rate * $roomQty * $totalNight;
                $extraPerson = $value['extra_bed'];
                $extraPrice = $value['extra_bed_price'] * $value['extra_bed'] * $totalNight * $roomQty;

                $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $service[0] . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value['name'] . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($roomPrice, 2) . '</td></tr>';
                if ($extraPerson > 0) {
                    $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person (' . $extraPerson . ')</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value['extra_bed_price'], 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($extraPrice, 2) . '</td></tr>';
                }
            }
            $discount = (!empty($request->coupon_amount && $request->coupon_amount > 0)) ? number_format($request->coupon_amount, 2) : '0.00';
            $tspinword = parent::AmountInWords($request->total_room_price);
            $customer_address = $request->customer_address1;
            $customer_address .= !empty($request->customer_city) ? ',<br>'. $request->customer_city : '';
            $customer_address .= !empty($state) ? ',<br>'. trim($state[0]) : '';
            $customer_address .= !empty($country) ? ',<br>'. $country[0] : '';
            $customer_address .= !empty($request->customer_zipcode) ? ', '. $request->customer_zipcode : '';

            $Message = str_replace(
                array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~usergstno~", "~usergstcompany~", "~hoteladdress~", "~hotelemail~", "~hotelgst~", "~hotelgstcompany~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~", "~tspinword~", "~payuid~"),
                array($this->site, $request->customer_name, $request->customer_phone, $request->customer_email, $customer_address, $customerGSTNo, $customerGSTCompany, $MasterHotel->real_address, $MasterHotel->contact_email, $hotelGSTNo, $hotelRegdCompany, $this->site . $Vendor->photo, date("d M Y h:i a"), $room_pricing, number_format($request->total_room_price, 2), $discount, number_format($request->sub_total_price, 2), number_format($request->tax_amount, 2), number_format($request->total_order_price, 2), '', '', '', $tspinword, ''),
                $HotelInvoice->source
            );
            $accdetails = ($request->account_details == '1') ? '<tr><td align="left" valign="top" style="font-family:Arial, Helvetica, sans-serif; font-size:14px; color:#000; border-bottom:1px dashed #000; padding-bottom:10px;"><h3><u>Account Details</u></h3><strong>Account Name : '. $request->account_name .'<br>Account No : '. $request->account_no .'<br>IFSC Code : '. $request->ifsc_code .'<br></strong></td></tr>' : '';
            $Message = str_replace('<tr> <td width="50%" align="left" valign="top" style="padding:5px 0 5px 5px;border-right:1px solid #000;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:10px;color:#000;border-bottom:1px dashed #000;"> Payment Method:  </td><td align="left" valign="top" style="padding:5px 0 5px 5px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;color:#000;border-bottom:1px dashed #000;"> Trasanction ID:  <br>Payment Reference:  </td></tr>', $accdetails, $Message);
            $head = ($request->est_type == 'estimate') ? '<h2 style="text-align: center;"><u>Estimate for '. $service[0] .'</u></h2>' : '<h2 style="text-align: center;"><u>Invoice for '. $service[0]  .'</u></h2>';
            $Message = str_replace('<body style="color:#000;">', '<body style="color:#000;">'. $head, $Message);
            // $Message = $head . $Message;
        }
        // echo $Message;exit;

        $HotelEstimate = new HotelEstimate([
            'invoice_id' => $invoice_id,
            'vendor_id' => $vendor_id,
            'vendor_name' => $Vendor->company,
            'customer_name' => trim($request->customer_name),
            'customer_email' => trim($request->customer_email),
            'customer_phone' => trim($request->customer_phone),
            'customer_address1' => trim($request->customer_address1),
            'customer_city' => trim($request->customer_city),
            'customer_state' => !empty($state) ? trim($state[0]) : '',
            'customer_zipcode' => trim($request->customer_zipcode),
            'gst_regd_no' => trim($request->gst_regd_no),
            'gst_company_name' => trim($request->gst_company_name),
            'gst_company_address' => trim($request->gst_company_address),
            'customer_country' => !empty($country) ? trim($country[0]) : '',
            // 'book_naration' => addslashes(trim($request->book_naration)),
            'service_type' => 'hotel',
            'service_category' => 'room',
            'service_name' => $service[0],
            'service_name_id' => $service[1],
            'service_city' => $request->service_city,
            'start_date' => date("Y-m-d", strtotime($start_date)),
            'end_date' => date("Y-m-d", strtotime($end_date)),
            'room_request' => $request->room_details,
            'room_details' => json_encode($room_data),
            'room_slug' => $room_slug,
            'start_time' => $MasterHotel->check_in_time,
            'end_time' => $MasterHotel->check_out_time,
            'total_room_category' => $total_room_category,
            'total_rooms' => $request->total_rooms,
            'total_guests' => $request->total_adult + $request->total_child,
            'total_adults' => $request->total_adult,
            'total_child' => $request->total_child,
            'extra_guests' => $extra_guests,
            'extra_person_price' => $extra_guest_price,
            'total_service_price' => $request->total_room_price,
            'sub_total_price' => $request->sub_total_price,
            'coupon_name' => $request->coupon_name,
            'coupon_code' => $request->coupon_code,
            'coupon_amount' => $request->coupon_amount,
            'tax_percentage' => ($request->tax_amount > 0) ? $request->tax_percentage : 0,
            'tax_amount' => $request->tax_amount,
            'service_charge' => $request->service_charge,
            'total_order_price' => $request->total_order_price,
            'estimate_type' => $est_type,
            'invoice' => $Message
        ]);
        // echo "<pre>";print_r($HotelEstimate);exit;
        if ($HotelEstimate->save()) {
            if ($request->send_mail == 1 && !empty(trim($request->customer_email))) {
                // $admin = User::where('role', 1)->first();
                $receipent = [$Vendor->email]; // , $admin->email
                $Subject = ($est_type == 'Estimate') ? 'Esitmate - '. $service[0] .' - Estimation ID - '. $invoice_id : 'Invoice - '. $service[0] .' - Booking ID - '. $invoice_id;

                try {
                    Mail::to($request->customer_email)
                        ->bcc($receipent)
                        ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                }
                catch(\Exception $e) {}
            }
            Session::flash('success', 'Estimation generated successfully.');
            return Redirect::to('hotel-estimates');
        } else {
            Session::flash('success', 'Unable to create estimation. Please try again.');
            return Redirect::to('create-hotel-estimate');
        }
    }

    public function createExtrabedBill()
    {
        if (!(parent::checkViewPrivilege(96))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $adminUser = (Auth::user()->role == 2) ? 1 : 0;
        //        $CityDetail = City::where(['state_id' => '4013'])->pluck('name', 'id')->toArray();
        $CityDetail = MasterHotel::select(DB::raw('DISTINCT(place) AS city'))->where('status', 'publish')->get()->pluck('city', 'city');
        $CountryData = Country::pluck('name', 'id');
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id');
        $account_name = $account_no = $account_ifsc = '';
        if ($vender_id == 3) {
            $account_name = 'OTDC LTD';
            $account_no = '50200063410951';
            $account_ifsc = 'HDFC0000122';
        }


        return view('hotels.create-extrabed-bill', compact('MasterHotel', 'CityDetail', 'CountryData', 'adminUser', 'account_name', 'account_no', 'account_ifsc'));
    }

    public function createExtrabedBillRequest(Request $request)
    {
        if (!(parent::checkWritePrivilege(96))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        // echo "<pre>";print_r($request->all());exit;
        $BookStatus = 1;
        $service = explode('~', $request->service_name_id);
        $check_date = explode(' - ', $request->check_date);
        $start_date =  $check_date[0];
        $end_date =  $check_date[1];

        $state = !empty($request->customer_state) ? explode('~', $request->customer_state) : [];
        $country = !empty($request->customer_country) ? explode('~', $request->customer_country) : [];
        if ($check_date[0] == $check_date[1]) {
            $days = 1;
        } else {
            $difference = strtotime($check_date[1]) - strtotime($check_date[0]);
            $days = round($difference / (60 * 60 * 24));
        }
        $room_details = json_decode($request->room_details, 1);

        $vendor_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $Vendor = User::find($vendor_id);

        $MasterHotel = MasterHotel::find($service[1]);

        // $cart_details = json_decode($request->cart_details, 1);
        // $room_data = array();
        // $rooms_array = array();
        // foreach ($cart_details as $value) {
        //     $room_data[$value['roomId']] = array('room_name' => $value['roomName'], 'quantity' => count($value['guestData']));
        //     array_push($rooms_array, $value['roomId']);
        // }
        // $total_room_category = count($cart_details);
        // $room_slug = implode('~', $rooms_array);

        $room_details = json_decode($request->room_details, 1);
        // $extra_guests = $extra_guest_price = 0;
        // foreach ($room_details as $value) {
        //     $extra_guests += ($value['extra_bed'] * $value['quantity']);
        //     $extra_guest_price += ($value['extra_bed'] * $value['extra_bed_price'] * $days * $value['quantity']);
        // }
        $invoice_id = $request->invoice_id;
        // $LastOrder = HotelEstimate::select(DB::raw('count(id) as totOrder'))->where('service_type', 'hotel')->first();
        // if ($LastOrder->totOrder > 0) {
        //     $LastInvoiceId = (int)$LastOrder->totOrder + 1;
        //     $invoice_id = date('dmy') . 'EB0' . $LastInvoiceId;
        // } else {
        //     $invoice_id = date('dmy') . 'EB01';
        // }
        $est_type = 'Bill';

        $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
        $Message = '';
        if (!empty($HotelInvoice)) {
            $check_date = date("d M Y", strtotime($check_date[0])) . ' - ' . date("d M Y", strtotime($check_date[1]));
            $Coupon_percent = $sgst = $cgst = 0;
            $totalNight = $days;
            $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
            $hotelRegdCompany = (!empty($MasterHotel->gst_legal_name)) ? $MasterHotel->gst_legal_name : 'N/A';
            $customerGSTNo = !empty($request->gst_regd_no) ? '<u><b>GSTN No: '. $request->gst_regd_no .'</b></u>' : '';
            $customerGSTCompany = !empty($request->gst_regd_no) ? '<u><b>Company Name: '. $request->gst_company_name .'</b></u>' : '';

            $room_pricing = '';
            foreach ($room_details as $value) {
                $roomQty = $value['quantity'];
                $rate = ($value['price'] / $totalNight);
                $roomPrice = $rate * $roomQty * $totalNight;

                $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $service[0] . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value['room_name'] .'('. $roomQty .')</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($roomPrice, 2) . '</td></tr>';

            }
            $discount = (!empty($request->coupon_amount && $request->coupon_amount > 0)) ? number_format($request->coupon_amount, 2) : '0.00';
            $tspinword = parent::AmountInWords($request->total_room_price);
            $customer_address = $request->customer_address1;
            $customer_address .= !empty($request->customer_city) ? ',<br>'. $request->customer_city : '';
            $customer_address .= !empty($state) ? ',<br>'. trim($state[0]) : '';
            $customer_address .= !empty($country) ? ',<br>'. $country[0] : '';
            $customer_address .= !empty($request->customer_zipcode) ? ', '. $request->customer_zipcode : '';

            $Message = str_replace(
                array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~usergstno~", "~usergstcompany~", "~hoteladdress~", "~hotelemail~", "~hotelgst~", "~hotelgstcompany~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~", "~tspinword~", "~payuid~"),
                array($this->site, $request->customer_name, $request->customer_phone, $request->customer_email, $customer_address, $customerGSTNo, $customerGSTCompany, $MasterHotel->real_address, $MasterHotel->contact_email, $hotelGSTNo, $hotelRegdCompany, $this->site . $Vendor->photo, date("d M Y h:i a"), $room_pricing, number_format($request->total_room_price, 2), $discount, number_format($request->sub_total_price, 2), number_format($request->tax_amount, 2), number_format($request->total_order_price, 2), '', '', '', $tspinword, ''),
                $HotelInvoice->source
            );
            $accdetails = ($request->account_details == '1') ? '<tr><td align="left" valign="top" style="font-family:Arial, Helvetica, sans-serif; font-size:14px; color:#000; border-bottom:1px dashed #000; padding-bottom:10px;"><h3><u>Account Details</u></h3><strong>Account Name : '. $request->account_name .'<br>Account No : '. $request->account_no .'<br>IFSC Code : '. $request->ifsc_code .'<br></strong></td></tr>' : '';
            $Message = str_replace('<tr> <td width="50%" align="left" valign="top" style="padding:5px 0 5px 5px;border-right:1px solid #000;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:10px;color:#000;border-bottom:1px dashed #000;"> Payment Method:  </td><td align="left" valign="top" style="padding:5px 0 5px 5px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;color:#000;border-bottom:1px dashed #000;"> Trasanction ID:  <br>Payment Reference:  </td></tr>', $accdetails, $Message);
            $head = ($request->est_type == 'estimate') ? '<h2 style="text-align: center;"><u>Estimate for '. $service[0] .'</u></h2>' : '<h2 style="text-align: center;"><u>Invoice for '. $service[0]  .'</u></h2>';
            $Message = str_replace('<body style="color:#000;">', '<body style="color:#000;">'. $head, $Message);
            // $Message = $head . $Message;
        }
        // echo $Message;exit;

        $HotelEstimate = new HotelEstimate([
            'invoice_id' => $invoice_id,
            'vendor_id' => $vendor_id,
            'vendor_name' => $Vendor->company,
            'customer_name' => trim($request->customer_name),
            'customer_email' => trim($request->customer_email),
            'customer_phone' => trim($request->customer_phone),
            'customer_address1' => trim($request->customer_address1),
            'customer_city' => trim($request->customer_city),
            'customer_state' => !empty($state) ? trim($state[0]) : '',
            'customer_zipcode' => trim($request->customer_zipcode),
            'gst_regd_no' => trim($request->gst_regd_no),
            'gst_company_name' => trim($request->gst_company_name),
            'gst_company_address' => trim($request->gst_company_address),
            'customer_country' => !empty($country) ? trim($country[0]) : '',
            // 'book_naration' => addslashes(trim($request->book_naration)),
            'service_type' => 'hotel',
            'service_category' => 'extra-person',
            'service_name' => $service[0],
            'service_name_id' => $service[1],
            'service_city' => $request->service_city,
            'start_date' => date("Y-m-d", strtotime($start_date)),
            'end_date' => date("Y-m-d", strtotime($end_date)),
            'room_request' => $request->cart_details,
            'room_details' => $request->room_details,
            'room_slug' => '',
            'start_time' => $MasterHotel->check_in_time,
            'end_time' => $MasterHotel->check_out_time,
            'total_room_category' => 0,
            'total_rooms' => 0,
            'total_guests' => 0,
            'total_adults' => 0,
            'total_child' => 0,
            'extra_guests' => 0,
            'extra_person_price' => 0,
            'total_service_price' => $request->total_room_price,
            'sub_total_price' => $request->sub_total_price,
            'coupon_name' => $request->coupon_name,
            'coupon_code' => $request->coupon_code,
            'coupon_amount' => $request->coupon_amount,
            'tax_percentage' => ($request->tax_amount > 0) ? $request->tax_percentage : 0,
            'tax_amount' => $request->tax_amount,
            'service_charge' => $request->service_charge,
            'total_order_price' => $request->total_order_price,
            'estimate_type' => $est_type,
            'invoice' => $Message
        ]);
        // echo "<pre>";print_r($HotelEstimate);exit;
        if ($HotelEstimate->save()) {
            if ($request->send_mail == 1 && !empty(trim($request->customer_email))) {
                // $admin = User::where('role', 1)->first();
                $receipent = [$Vendor->email]; // , $admin->email
                $Subject = ($est_type == 'Estimate') ? 'Esitmate - '. $service[0] .' - Estimation ID - '. $invoice_id : 'Invoice - '. $service[0] .' - Booking ID - '. $invoice_id;

                try {
                    Mail::to($request->customer_email)
                        ->bcc($receipent)
                        ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                }
                catch(\Exception $e) {}
            }
            Session::flash('success', 'Bill generated successfully.');
            return Redirect::to('hotel-estimates');
        } else {
            Session::flash('success', 'Unable to create bill. Please try again.');
            return Redirect::to('create-extrabed-bill');
        }
    }

    public function hotelInventory()
    {
        if (!(parent::checkViewPrivilege(14))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');

        return view('hotels.hotel-inventory', compact('MasterHotel'));
    }

    public function getHotelInventory(Request $request)
    {

        $aColumns = array('room_id', 'initial_quantity', 'total_available', 'total_booked', 'total_blocked', 'total_online_completed', 'total_online_pending', 'total_offline_completed', 'total_offline_pending', 'total_tour_booking', 'id');
        $sIndexColumn = "id";
        $sTable = "master_inventory";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = " ORDER BY id DESC ";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $sWhere = 'WHERE `vendor_id` = ' . $vender_id;
        if (!empty($_POST['searchValue1']) || !empty($_POST['searchValue2'])) {
            $condition1 = '';
            $condition2 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                $condition1 .= ' AND hotel_id = "' . $_POST['searchValue1'] . '"';
            }
            if (!empty($_POST['searchValue2'])) {
                $condition2 .= ' AND date LIKE "' . date("Y-m-d", strtotime($_POST['searchValue2'])) . '"';
            }
            $sWhere .= $condition1 . $condition2;
        }
        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS * FROM   $sTable $sWhere $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );
        $tot_available = $tot_booked = $tot_blocked = $tot_online_completed = $tot_online_pending = $tot_offline_completed = $tot_offline_pending = $tot_tour_booking = 0;
        foreach ($rResult as $aRow) {
            $row = array();
            $RoomDetails = HotelRoom::where(['id' => $aRow->room_id, 'status' => 'publish'])->first();
            if (empty($RoomDetails)) {
                continue;
            }

            $row[] = $RoomDetails->title;
            $row[] = $aRow->initial_quantity;
            $row[] = $aRow->total_available;
            $row[] = ($aRow->total_booked > 0) ? '<a href="' . url('hotel-orders?roomId=' . $RoomDetails->id . '&date=' . $_POST['searchValue2']) . '" target="_blank">' . $aRow->total_booked . '</a>' : $aRow->total_booked;
            $row[] = $aRow->total_blocked;
            $row[] = $aRow->total_online_completed;   //($aRow->total_online_completed > 0) ? '<a href="javascript:void(0)" class="total-booking" data-id="' . $RoomDetails->id . '">' . $aRow->total_online_completed . '</a>' :
            $row[] = $aRow->total_online_pending;     //($aRow->total_online_pending > 0) ? '<a href="javascript:void(0)" class="total-booking" data-id="' . $RoomDetails->id . '">' . $aRow->total_online_pending . '</a>' :
            $row[] = $aRow->total_offline_completed;  //($aRow->total_offline_completed > 0) ? '<a href="javascript:void(0)" class="total-booking" data-id="' . $RoomDetails->id . '">' . $aRow->total_offline_completed . '</a>' :
            $row[] = $aRow->total_offline_pending;    //($aRow->total_offline_pending > 0) ? '<a href="javascript:void(0)" class="total-booking" data-id="' . $RoomDetails->id . '">' . $aRow->total_offline_pending . '</a>' :
            $row[] = $aRow->total_tour_booking;

            $output['data'][] = $row;

            $tot_available += $aRow->total_available;
            $tot_booked += $aRow->total_booked;
            $tot_blocked += $aRow->total_blocked;
            $tot_online_completed += $aRow->total_online_completed;
            $tot_online_pending += $aRow->total_online_pending;
            $tot_offline_completed += $aRow->total_offline_completed;
            $tot_offline_pending += $aRow->total_offline_pending;
            $tot_tour_booking += $aRow->total_tour_booking;
        }
        $output['total'] = [
            'tot_available' => $tot_available,
            'tot_booked' => $tot_booked,
            'tot_blocked' => $tot_blocked,
            'tot_online_completed' => $tot_online_completed,
            'tot_online_pending' => $tot_online_pending,
            'tot_offline_completed' => $tot_offline_completed,
            'tot_offline_pending' => $tot_offline_pending,
            'tot_tour_booking' => $tot_tour_booking
        ];
        echo json_encode($output);
        exit;
    }

    public function hotelInventorySummary()
    {
        if (!(parent::checkViewPrivilege(67))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');

        return view('hotels.hotel-inventory-summary', compact('MasterHotel'));
    }

    public function getInventorySummary(Request $request)
    {

        $aColumns = array('date', 'initial_quantity', 'total_available', 'total_booked', 'total_blocked');
        $sIndexColumn = "id";
        $sTable = "master_inventory";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = "";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $sWhere = 'WHERE `vendor_id` = ' . $vender_id;
        if (!empty($_POST['searchValue1']) || !empty($_POST['searchValue2'])) {
            $condition1 = '';
            $condition2 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                $condition1 .= ' AND hotel_id = "' . $_POST['searchValue1'] . '"';
                $HotelRoom = HotelRoom::where(['hotel_id' => $_POST['searchValue1'], 'status' => 'publish'])->pluck('id')->toArray();
                if (!empty($HotelRoom)) {
                    $condition1 .= ' AND room_id in (' . implode(',', $HotelRoom) . ')';
                }
            }
            if (!empty($_POST['searchValue2'])) {
                $check_date = explode(' - ', $_POST['searchValue2']);
                $start = date("Y-m-d", strtotime($check_date[0]));
                $end = date("Y-m-d", strtotime($check_date[1]));
                $condition2 .= ' AND date between "' . $start . '" AND "' . $end . '"';
            }
            $sWhere .= $condition1 . $condition2;
        }
        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS date, SUM(`initial_quantity`) initial_quantity, SUM(`total_available`) total_available, SUM(`total_booked`) total_booked, SUM(`total_blocked`) total_blocked FROM $sTable $sWhere GROUP BY date $sOrder $sLimit";
        //    echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );

        foreach ($rResult as $aRow) {
            $row = array();
            $OrderMaster = OrderMaster::select(DB::raw('sum(total_rooms) AS totCancelled'))
                ->where(['service_type' => 'hotel', 'service_name_id' => $_POST['searchValue1'], 'status' => 'cancelled', 'payment_status' => 'success'])
                ->where('start_date', '<=', $aRow->date)
                ->where('end_date', '>', $aRow->date)
                ->first();
            $total_cancelled = 0;
            if (!empty($OrderMaster->totCancelled)) {
                $total_cancelled = $OrderMaster->totCancelled;
            }

            $row[] = date("d M Y", strtotime($aRow->date));
            $row[] = $aRow->initial_quantity;
            $row[] = $aRow->total_available;
            $row[] = ($aRow->total_booked > 0) ? '<a href="' . url('hotel-orders?hotelId=' . $_POST['searchValue1'] . '&date=' . $aRow->date) . '" target="_blank">' . $aRow->total_booked . '</a>' : $aRow->total_booked;
            $row[] = $aRow->total_blocked;
            $row[] = $total_cancelled;

            $output['data'][] = $row;
        }
        echo json_encode($output);
        exit;
    }

    public function hotelAvailability()
    {
        if (!(parent::checkViewPrivilege(10))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'asc')->pluck('name', 'id');

        return view('hotels.hotel-availability', compact('MasterHotel'));
    }

    public function cancelOptions($Id = null, $orderId = null)
    {
        if (!(parent::checkWritePrivilege(28))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $OrderMasterData = OrderMaster::where('id', $Id)
            ->where('order_id', $orderId)
            // ->where('start_date', '>', date("Y-m-d"))
            ->where('status', '!=', 'partially-cancelled')
            ->where('status', '!=', 'cancelled')
            ->first();
        if (!empty($OrderMasterData)) {
            $OrderDetailsData = OrderDetail::select('room_number', 'service_item_name', 'total_adult', 'total_child', 'extra_bed', 'service_item_quantity')->where('order_master_id', $OrderMasterData->id)->groupBy('room_number')->get();
            $requested_rooms = json_decode($OrderMasterData->room_request, 1);
            foreach ($requested_rooms as $key => $value) {
                $HotelRoom = HotelRoom::find($value['id']);
                $requested_rooms[$key]['name'] = $HotelRoom->title;
            }
            $room_details = json_decode($OrderMasterData->room_details, 1);
            $days = 0;
            if ($OrderMasterData->start_date == $OrderMasterData->end_date) {
                $days = 1;
            } else {
                $difference = strtotime($OrderMasterData->end_date) - strtotime($OrderMasterData->start_date);
                $days = round($difference / (60 * 60 * 24));
            }
            return view('hotels.cancel-option', compact('OrderMasterData', 'OrderDetailsData', 'requested_rooms', 'room_details', 'days'));
        } else {
            return Redirect::to('hotel-orders');
        }
    }

    public function hotelCancelOprsn(Request $request)
    {
        if ($request->request_type == 'shift_order_date') {
            $status = 1;
            $OrderMaster = OrderMaster::find($request->orderId);
            $days = 0;
            if ($OrderMaster->start_date == $OrderMaster->end_date) {
                $days = 1;
            } else {
                $difference = strtotime($OrderMaster->end_date) - strtotime($OrderMaster->start_date);
                $days = round($difference / (60 * 60 * 24));
            }
            $start_date = date("Y-m-d", strtotime($request->startDate));
            $end_date = date("Y-m-d", strtotime($start_date . ' + ' . $days . ' days'));
            if ($OrderMaster->start_date == $OrderMaster->end_date) {
                $end_date = $start_date;
            }
            $chko_date = ($start_date == $end_date) ? date("Y-m-d", strtotime($end_date)) : date("Y-m-d", strtotime($end_date  . '-1 days'));
            $BlockedHotel = BlockedHotel::where('hotel_id', $OrderMaster->service_name_id)
                ->whereBetween('block_date', [$start_date, $chko_date])
                ->pluck('rooms')->toArray();
            $BlockedRooms = array();
            if (!empty($BlockedHotel)) {
                $BlockedRoomsStr = implode(",", $BlockedHotel);
                $BlockedRooms = explode(",", $BlockedRoomsStr);
                $BlockedRooms = array_unique($BlockedRooms);
            }
            $room_details = json_decode($OrderMaster->room_details, 1);
            foreach ($room_details as $key => $value) {
                for ($i = 0; $i < $days; $i++) {
                    if (!empty($BlockedRooms) && in_array($key, $BlockedRooms)) {
                        $status = 0;
                        continue 2;
                    }
                    $checkDate = date("Y-m-d", strtotime($start_date . ' + ' . $i . ' days'));
                    $MasterInventory = MasterInventory::where(["date" => $checkDate, 'room_id' => $key])->first();
                    if ($MasterInventory->total_available < $value['quantity']) {
                        $status = 0;
                        continue 2;
                    }
                }
            }
            if ($status == 1) {
                $MasterHotel = MasterHotel::find($OrderMaster->service_name_id);
                foreach ($room_details as $key => $value) {
                    $HotelRoom = HotelRoom::find($key);
                    for ($i = 0; $i < $days; $i++) {
                        $checkDate = date("Y-m-d", strtotime($OrderMaster->start_date . ' + ' . $i . ' days'));
                        $MasterInventory = MasterInventory::where(["date" => $checkDate, 'room_id' => $key])->first();
                        if (!empty($MasterInventory)) {
                            if ($OrderMaster->book_from == 'blocked') {
                                $MasterInventory->total_blocked += $value['quantity'];
                                $MasterInventory->total_booked -= $value['quantity'];
                                $MasterInventory->total_offline_completed -= $value['quantity'];
                            } else {
                                $MasterInventory->total_available += $value['quantity'];
                                $MasterInventory->total_booked -= $value['quantity'];
                                if ($OrderMaster->order_type != 'online' || ($OrderMaster->order_type == 'online' && !empty($OrderMaster->offline_long_url))) {
                                    $MasterInventory->total_offline_completed -= $value['quantity'];
                                } else {
                                    $MasterInventory->total_online_completed -= $value['quantity'];
                                }
                            }

                            $MasterInventory->save();
                            $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $MasterInventory->date])
                                            ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                            ->first();
                            if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id) && $OrderMaster->book_from != 'blocked') {
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                ->where('block_date', $MasterInventory->date)
                                                ->where('rooms', $MasterInventory->room_id)
                                                ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                                ->get()->toArray();
                                $closed = 'false';
                                if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                    $closed = "true";
                                }
                                $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                            <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                <AvailRateUpdate locatorID="1">
                                                    <DateRange from="'. $MasterInventory->date . '" to="' . $MasterInventory->date .'"/>
                                                    <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                                </AvailRateUpdate>
                                            </AvailRateUpdateRQ>';
                                DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('cancel_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                                DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('cancel_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                            if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id) && $OrderMaster->book_from != 'blocked') {
                                $closed = "Open";
                                $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                            ->get()->toArray();
                                if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                    $closed = "Close";
                                }
                                $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                                if (!empty($InvRateplanData)) {
                                    $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                    <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                        <StatusApplicationControl Start="'. $MasterInventory->date .'" End="'. $MasterInventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                        <RestrictionStatus Status="'. $closed .'" />
                                                    </AvailStatusMessage>
                                                </AvailStatusMessages>
                                            </OTA_HotelAvailNotifRQ>';
                                    DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('cancel_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                                }
                            }
                        }
                    }
                }
                $OrderMasterNew = $OrderMaster->toArray();
                $OrderMaster->status = 'partially-cancelled';
                $OrderMaster->save();
                unset($OrderMasterNew['id']);
                $OrderMasterNew['start_date'] = $start_date;
                $OrderMasterNew['end_date'] = $end_date;
                $OrderMasterNew['book_from'] = 'live';
                $OrderMasterNew['created_at'] = date("Y-m-d H:i:s", strtotime($OrderMaster->created_at));
                $OrderMasterNew['updated_at'] = date("Y-m-d H:i:s");
                $OrderMasterId = DB::table('order_masters')->insertGetId($OrderMasterNew);

                $OrderDetailsNew = array();
                $OrderDetails = OrderDetail::where('order_master_id', $request->orderId)->orderBy('start_date', 'asc')->get();
                $calculate_date = $start_date;
                foreach ($OrderDetails as $key => $value) {
                    $temp = $value->toArray();
                    if (!isset($old_date)) {
                        $old_date = $value->start_date;
                    }
                    if ($temp['start_date'] == $old_date) {
                        $temp['start_date'] = $calculate_date;
                        if ($OrderMaster->start_date == $OrderMaster->end_date) {
                            $temp['end_date'] = $temp['start_date'];
                        } else {
                            $temp['end_date'] = date("Y-m-d", strtotime($calculate_date . ' + 1 days'));
                        }
                    } else {
                        $old_date = $value->start_date;
                        $calculate_date = date("Y-m-d", strtotime($calculate_date . ' + 1 days'));
                        $temp['start_date'] = $calculate_date;
                        $temp['end_date'] = date("Y-m-d", strtotime($calculate_date . ' + 1 days'));
                    }
                    // $temp['created_at'] = date("Y-m-d H:i:s");
                    $temp['updated_at'] = date("Y-m-d H:i:s");
                    unset($temp['id']);
                    $temp['order_master_id'] = $OrderMasterId;
                    array_push($OrderDetailsNew, $temp);

                    $MasterInventory = MasterInventory::where(["date" => $calculate_date, 'room_id' => $temp['service_item_id']])->first();
                    if (!empty($MasterInventory)) {
                        $MasterInventory->total_available -= 1;
                        $MasterInventory->total_booked += 1;
                        if ($OrderMaster->status == 'completed') {
                            if ($OrderMaster->order_type != 'online' || ($OrderMaster->order_type == 'online' && !empty($OrderMaster->offline_long_url))) {
                                $MasterInventory->total_offline_completed += 1;
                            } else {
                                $MasterInventory->total_online_completed += 1;
                            }
                        }
                        //  else {
                        //     if ($OrderMaster->order_type == 'offline') {
                        //         $MasterInventory->total_offline_pending += 1;
                        //     } else {
                        //         $MasterInventory->total_online_pending += 1;
                        //     }
                        // }
                        $MasterInventory->save();
                        $HotelRoom = HotelRoom::find($MasterInventory->room_id);
                        $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $MasterInventory->date])
                                        ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                        ->first();
                        if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                        ->where('block_date', $MasterInventory->date)
                                        ->where('rooms', $MasterInventory->room_id)
                                        ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                        ->get()->toArray();
                            $closed = 'false';
                            if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                $closed = "true";
                            }
                            $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                        <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                            <AvailRateUpdate locatorID="1">
                                                <DateRange from="'. $MasterInventory->date . '" to="' . $MasterInventory->date .'"/>
                                                <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                            </AvailRateUpdate>
                                        </AvailRateUpdateRQ>';
                            DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('shift_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                            DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('shift_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                        }
                        if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                            $closed = "Open";
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                        ->where('block_date', $MasterInventory->date)
                                        ->where('rooms', $MasterInventory->room_id)
                                        ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                        ->get()->toArray();
                            if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                $closed = "Close";
                            }
                            $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                            if (!empty($InvRateplanData)) {
                                $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                            <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                    <StatusApplicationControl Start="'. $MasterInventory->date .'" End="'. $MasterInventory->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                    <RestrictionStatus Status="'. $closed .'" />
                                                </AvailStatusMessage>
                                            </AvailStatusMessages>
                                        </OTA_HotelAvailNotifRQ>';
                                DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('shift_booking', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                            }
                        }
                    }
                    OrderDetail::find($value->id)->update(['status' => 'partially-cancelled']);
                }
                OrderDetail::insert($OrderDetailsNew);

                $Vendor = User::find($OrderMaster->vendor_id);

                $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
                $Subject = $Message = '';
                if (!empty($HotelInvoice)) {
                    $Subject = 'Booking Shifting - ' . $OrderMasterNew['service_name'] . ' - Booking ID - ' . $OrderMasterNew['invoice_id'];
                    $room_html = '';
                    $room_details = json_decode($OrderMasterNew['room_details'], 1);
                    foreach ($room_details as $value) {
                        $room_html .= $value['quantity'] . ' x ' . $value['room_name'] . ', ';
                    }
                    $room_html = trim($room_html, ', ');
                    $check_date = date("M d Y", strtotime($start_date)) . ' - ' . date("M d Y", strtotime($end_date));

                    $difference = strtotime(date("Y-m-d", strtotime($end_date))) - strtotime(date("Y-m-d", strtotime($start_date)));
                    $totalNight = floor($difference / (60 * 60 * 24));

                    $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                    $customerGSTNo = (!empty($OrderMaster->gst_regd_no)) ? $OrderMaster->gst_regd_no : 'N/A';

                    $OrderDeatil = OrderDetail::select('service_item_name', DB::raw('count(service_item_id) as totalRoom'), DB::raw('sum(service_item_id) as totQty'), DB::raw('sum(unit_total_price - total_extrabed_price) as totalRoomPrice'), DB::raw('sum(total_extrabed_price) as totextraBedPrice'), DB::raw('sum(extra_bed) as extraBed'))
                        ->where('order_master_id', $OrderMasterId)
                        ->groupBy('service_item_id')
                        ->get();
                    $room_pricing = '';
                    foreach ($OrderDeatil as $value) {
                        $rate = $value->totalRoomPrice / $value->totalRoom;
                        $roomQty = $value->totalRoom / $totalNight;

                        $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $OrderMaster->invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $OrderMaster->service_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->service_item_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totalRoomPrice, 2) . '</td></tr>';
                        if ($value->extraBed > 0) {
                            $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->extraBed . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice / $value->extraBed, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice, 2) . '</td></tr>';
                        }
                    }

                    $Message = "<p style='color:#000000;'>Dear " . $OrderMasterNew['customer_name'] . ",</p>";
                    $Message .= "<p style='color:#000000;'>Your reservation booking at " . $OrderMasterNew['service_name'] . " for date <b>[" . date("M d Y", strtotime($OrderMaster->start_date)) . " - " . date("M d Y", strtotime($OrderMaster->end_date)) . "]</b> has been successfully changed to <b>[" . $check_date . "]</b>.</p>";
                    $Message .= "<p style='color:#000000;'>For more login to <a href='" . $this->frontendUrl . "' target='_blank'>website</a> and check booking history.</p>";
                    $Message .= "<p style='color:#000000;'>Thanks & Regards, <br>Odisha Tourism</p>";

                    $recepient = $OrderMaster->customer_email;
                    $User = User::find($OrderMaster->customer_id);
                    if (!empty($User) && $User->access_type == 'agent') {
                        $recepient = $User->email;
                        $CustomerInvoice = EmailTemplate::where('ref_code', 'hotelAgentInvoice')->first();
                        if (!empty($CustomerInvoice)) {
                            $msg = str_replace(
                                array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~vendorLogo~", "~invoiceid~", "~orderdate~", "~hotelname~", "~roomdetails~", "~checkdate~", "~hotelemail~"),
                                array($this->site, $OrderMasterNew['customer_name'], $OrderMasterNew['customer_phone'], $OrderMasterNew['customer_email'], $OrderMasterNew['customer_address1'], $MasterHotel->real_address, $this->site . $Vendor->photo, $OrderMasterNew['invoice_id'], date("M d Y h:i a", strtotime($OrderMasterNew['created_at'])) .'<br><b>'. $OrderMasterNew['invoice_serial'] .'<b>', $OrderMasterNew['service_name'], $room_html, $check_date, $MasterHotel->contact_email),
                                $CustomerInvoice->source
                            );
                            Mail::to($OrderMaster->customer_email)->send(new \App\Mail\RegistrationMailUser($Message . $msg, $Subject));
                        }
                    }
                    $tspinword = parent::AmountInWords($OrderMaster->total_service_price);
                    $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                    $hotelRegdCompany = (!empty($MasterHotel->gst_legal_name)) ? $MasterHotel->gst_legal_name : 'N/A';
                    $customerGSTNo = (!empty($OrderMaster->gst_regd_no)) ? '<u><b>GSTN No: ' . $OrderMaster->gst_regd_no . '</b></u>' : '';
                    $customerGSTCompany = (!empty($OrderMaster->gst_company_name)) ? '<u><b>Company Name: ' . $OrderMaster->gst_company_name . '</b></u>' : '';

                    $customer_address = $OrderMaster->customer_address1;
                    $customer_address .= !empty($OrderMaster->customer_city) ? ',<br>'. $OrderMaster->customer_city : '';
                    $customer_address .= !empty($OrderMaster->customer_state) ? ',<br>'. $OrderMaster->customer_state : '';
                    $customer_address .= !empty($OrderMaster->customer_country) ? ',<br>'. $OrderMaster->customer_country : '';
                    $customer_address .= !empty($OrderMaster->customer_zipcode) ? ', '. $OrderMaster->customer_zipcode : '';

                    $Message .= str_replace(
                        array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~usergstno~", "~usergstcompany~", "~hoteladdress~", "~hotelemail~", "~hotelgst~", "~hotelgstcompany~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~", "~tspinword~"),
                        array($this->site, $OrderMasterNew['customer_name'], $OrderMasterNew['customer_phone'], $OrderMasterNew['customer_email'], $customer_address, $customerGSTNo, $customerGSTCompany, $MasterHotel->real_address, $MasterHotel->contact_email, $hotelGSTNo, $hotelRegdCompany, $this->site . $Vendor->photo, date("d M Y h:i a", strtotime($OrderMasterNew['created_at'])) .'<br><b>'. $OrderMasterNew['invoice_serial'] .'<b>', $room_pricing, number_format($OrderMasterNew['total_service_price'], 2), number_format($OrderMasterNew['coupon_amount'], 2), number_format($OrderMasterNew['sub_total_price'], 2), number_format($OrderMasterNew['tax_amount'], 2), number_format($OrderMasterNew['total_order_price'], 2), $OrderMasterNew['payment_method'], $OrderMasterNew['transaction_id'], $OrderMasterNew['coupon_name'], $tspinword),
                        $HotelInvoice->source
                    );
                    $service_mail = $MasterHotel->contact_email;
                    if (!empty($MasterHotel->additional_email)) {
                        $service_mail = !empty($service_mail) ? $service_mail .','. $MasterHotel->additional_email : $MasterHotel->additional_email;
                    }

                    $confirm_voucher = $OrderMaster->confimation_voucher;
                    $new_voucher = str_replace(array(date("d M Y", strtotime($OrderMaster->end_date)), date("d M Y", strtotime($OrderMaster->start_date))), array(date("d M Y", strtotime($end_date)), date("d M Y", strtotime($start_date))), $confirm_voucher);

                    OrderMaster::find($OrderMasterId)->update(['invoice' => $Message, 'confimation_voucher' => $new_voucher]);
                }

                $admin = User::where('role', 1)->first();
                $bcc = array($Vendor->email, $admin->email);
                if (!empty($service_mail) && $Vendor->id == 1) {
                    $bcc = array_merge($bcc, explode(',', $service_mail));
                }
                try {
                    Mail::to($recepient)
                        ->bcc($bcc)
                        ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
                }
                catch(\Exception $e) {}

                // parent::updateMmtInventory($OrderMasterNew['vendor_id'], $OrderMasterNew['service_name_id']);

                $responce['status'] = 1;
                $responce['message'] = 'Order placed successfully';
            } else {
                $responce['status'] = 0;
                $responce['message'] = 'No room available between these dates. Please change the check in date and try again.';
            }
        } elseif ($request->request_type == 'cancel-date') {
            $start_date = date("Y-m-d", strtotime($request->startDate));
            $end_date = date("Y-m-d", strtotime($request->endDate));
            $difference = strtotime($end_date) - strtotime($start_date);
            $days = round($difference / (60 * 60 * 24));
            $date_array = array();
            for ($i = 0; $i < $days; $i++) {
                $checkDate = date("Y-m-d", strtotime($start_date . ' + ' . $i . ' days'));
                array_push($date_array, $checkDate);
            }
            $OrderMaster = OrderMaster::find($request->orderId);
            $OrderMasterNew = $OrderMaster->toArray();
            $OrderMaster->status = 'partially-cancelled';
            $OrderMaster->save();
            unset($OrderMasterNew['id']);
            $OrderMasterNew['start_date'] = $start_date;
            $OrderMasterNew['end_date'] = $end_date;
            // $OrderMasterNew['created_at'] = date("Y-m-d H:i:s");
            $OrderMasterNew['updated_at'] = date("Y-m-d H:i:s");
            $OrderMasterId = DB::table('order_masters')->insertGetId($OrderMasterNew);

            $OrderDetailsNew = array();
            $Coupon_percent = $Coupon_price = $extra_bed_price = $total_service_price = $total_gst = $total_room_price = 0;
            $OrderDetails = OrderDetail::where('order_master_id', $request->orderId)->orderBy('start_date', 'asc')->get();
            foreach ($OrderDetails as $key => $value) {
                if (in_array($value->start_date, $date_array)) {
                    $temp = $value->toArray();
                    // $temp['created_at'] = date("Y-m-d H:i:s");
                    $temp['updated_at'] = date("Y-m-d H:i:s");
                    unset($temp['id']);
                    $temp['order_master_id'] = $OrderMasterId;
                    array_push($OrderDetailsNew, $temp);
                } else {
                    $extra_bed_price += $value->total_extrabed_price;
                    $total_room_price += $value->total_room_price;
                    $total_gst += $value->tax_amount;
                    $total_service_price += $value->unit_total_price;
                    $Coupon_price += $value->coupon_amount;

                    $MasterInventory = MasterInventory::where(["date" => $value->start_date, 'room_id' => $value->service_item_id])->first();
                    if (!empty($MasterInventory)) {
                        $MasterInventory->total_available += 1;
                        $MasterInventory->total_booked -= 1;
                        if ($OrderMaster->status == 'completed') {
                            if ($OrderMaster->order_type == 'offline') {
                                $MasterInventory->total_offline_completed -= 1;
                            } else {
                                $MasterInventory->total_online_completed -= 1;
                            }
                        } else {
                            if ($OrderMaster->order_type == 'offline') {
                                $MasterInventory->total_offline_pending -= 1;
                            } else {
                                $MasterInventory->total_online_pending -= 1;
                            }
                        }
                        $MasterInventory->save();
                    }
                }
                OrderDetail::find($value->id)->update(['status' => 'partially-cancelled']);
            }
            OrderDetail::insert($OrderDetailsNew);

            $refund_amount = $total_room_price;
            $NewOrderMaster = OrderMaster::find($OrderMasterId);
            $NewOrderMaster->extra_person_price -= $extra_bed_price;
            $NewOrderMaster->total_service_price -= $total_service_price; // ($total_room_price - $total_gst);
            $NewOrderMaster->coupon_amount -= $Coupon_price;
            $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price - $NewOrderMaster->coupon_amount;

            $NewOrderMaster->tax_amount -= $total_gst;
            $NewOrderMaster->total_order_price = $NewOrderMaster->sub_total_price + $NewOrderMaster->tax_amount + $NewOrderMaster->service_charge;
            $NewOrderMaster->save();

            $RefundData = new CustomerRefund([
                'vendor_id' => $OrderMaster->vendor_id,
                'order_id' => $OrderMaster->order_id,
                'cancel_date' => date("Y-m-d"),
                'refund_amount' => $refund_amount,
                'customer_id' => $OrderMaster->customer_id,
                'payment_method' => $OrderMaster->payment_gateway,
                'service_type' => 'hotel',
                'order_date' => $OrderMaster->created_at,
                'paid_amount' => $OrderMaster->total_order_price,
                'refund_status' => 'processing'
            ]);
            $RefundData->save();
            OrderMaster::find($OrderMaster->id)->update(['refund_amount' => $refund_amount, 'refund_tax' => $total_gst, 'cancel_date' => date("Y-m-d H:i:s")]);

            $Vendor = User::find($NewOrderMaster->vendor_id);
            $MasterHotel = MasterHotel::find($NewOrderMaster->service_name_id);
            $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
            $Subject = $Message = '';
            if (!empty($HotelInvoice)) {
                $Subject = 'Order Adjustment - ' . $OrderMasterNew['service_name'] . ' - Booking ID - ' . $OrderMasterNew['invoice_id'];
                $room_html = '';
                $room_details = json_decode($NewOrderMaster->room_details, 1);
                foreach ($room_details as $value) {
                    $room_html .= $value['quantity'] . ' x ' . $value['room_name'] . ', ';
                }
                $room_html = trim($room_html, ', ');
                $check_date = date("M d Y", strtotime($start_date)) . ' - ' . date("M d Y", strtotime($end_date));

                $difference = strtotime(date("Y-m-d", strtotime($end_date))) - strtotime(date("Y-m-d", strtotime($start_date)));
                $totalNight = floor($difference / (60 * 60 * 24));

                $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                $customerGSTNo = (!empty($NewOrderMaster->gst_regd_no)) ? $NewOrderMaster->gst_regd_no : 'N/A';

                $OrderDeatil = OrderDetail::select('service_item_name', DB::raw('count(service_item_id) as totalRoom'), DB::raw('sum(service_item_id) as totQty'), DB::raw('sum(unit_total_price - total_extrabed_price) as totalRoomPrice'), DB::raw('sum(total_extrabed_price) as totextraBedPrice'), DB::raw('sum(extra_bed) as extraBed'))
                    ->where('order_master_id', $OrderMasterId)
                    ->groupBy('service_item_id')
                    ->get();
                $room_pricing = '';
                foreach ($OrderDeatil as $value) {
                    $rate = $value->totalRoomPrice / $value->totalRoom;
                    $roomQty = $value->totalRoom / $totalNight;

                    $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $NewOrderMaster->invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $NewOrderMaster->service_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->service_item_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totalRoomPrice, 2) . '</td></tr>';
                    if ($value->extraBed > 0) {
                        $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->extraBed . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice / $value->extraBed, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice, 2) . '</td></tr>';
                    }
                }

                $Message = "<p style='color:#000000;'>Dear " . $NewOrderMaster->customer_name . ",</p>";
                $Message .= "<p style='color:#000000;'>Your reservation booking at " . $NewOrderMaster->service_name . " for date [" . date("M d Y", strtotime($OrderMaster->start_date)) . " - " . date("M d Y", strtotime($OrderMaster->end_date)) . "] has been sucessfully changed to [" . $check_date . "].</p>";

                $recepient = $OrderMaster->customer_email;
                $User = User::find($OrderMaster->customer_id);
                if (!empty($User) && $User->access_type == 'agent') {
                    $recepient = $User->email;
                    $CustomerInvoice = EmailTemplate::where('ref_code', 'hotelAgentInvoice')->first();
                    if (!empty($CustomerInvoice)) {
                        $msg = str_replace(
                            array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~vendorLogo~", "~invoiceid~", "~orderdate~", "~hotelname~", "~roomdetails~", "~checkdate~", "~hotelemail~"),
                            array($this->site, $NewOrderMaster->customer_name, $NewOrderMaster->customer_phone, $NewOrderMaster->customer_email, $NewOrderMaster->customer_address1, $MasterHotel->real_address, $this->site . $Vendor->photo, $NewOrderMaster->invoice_id, date("M d Y h:i a", strtotime($NewOrderMaster->created_at)), $NewOrderMaster->service_name, $room_html, $check_date, $MasterHotel->contact_email),
                            $CustomerInvoice->source
                        );
                        Mail::to($OrderMaster->customer_email)->send(new \App\Mail\RegistrationMailUser($Message . $msg, $Subject));
                    }
                }
                $Message .= "<p style='color:#000000;'>An amount of &#8377;" . number_format($refund_amount, 2) . " will be refunded within 14 working days.</p>";
                $Message .= "<p style='color:#000000;'>For more login to <a href='" . $this->frontendUrl . "' target='_blank'>website</a> and check booking history.</p>";
                $Message .= "<p style='color:#000000;'>Thanks & Regards, <br>Odisha Tourism</p>";
                $Message .= str_replace(
                    array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~hotelemail~", "~vendorname~", "~hotelgst~", "~usergst~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~"),
                    array($this->site, $NewOrderMaster->customer_name, $NewOrderMaster->customer_phone, $NewOrderMaster->customer_email, $NewOrderMaster->customer_address1, $MasterHotel->real_address, $MasterHotel->contact_email, $Vendor->company, $hotelGSTNo, $customerGSTNo, $this->site . $Vendor->photo, date("M d Y h:i a", strtotime($NewOrderMaster->created_at)), $room_pricing, $NewOrderMaster->total_service_price, $NewOrderMaster->coupon_amount, $NewOrderMaster->sub_total_price, $NewOrderMaster->tax_amount, $NewOrderMaster->total_order_price, strtoupper($NewOrderMaster->payment_gateway), $NewOrderMaster->transaction_id, $NewOrderMaster->coupon_name),
                    $HotelInvoice->source
                );
                $service_mail = $MasterHotel->contact_email;
                OrderMaster::find($OrderMasterId)->update(['invoice' => $Message]);
            }

            $admin = User::where('role', 1)->first();
            $bcc = array($Vendor->email, $admin->email);
            if (!empty($service_mail)) {
                $bcc = array_merge($bcc, explode(',', $service_mail));
            }
            Mail::to($recepient)
                ->bcc($bcc)
                ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));

            // parent::updateMmtInventory($NewOrderMaster->vendor_id, $NewOrderMaster->service_name_id);

            $responce['status'] = 1;
            $responce['message'] = 'Order placed successfully';
        } elseif ($request->request_type == 'cancel-room') {
            $room_details = $request->roomData;
            $OrderMaster = OrderMaster::find($request->orderId);
            $room_request = json_decode($OrderMaster->room_request, 1);
            $Order_room_details = json_decode($OrderMaster->room_details, 1);
            $OrderMasterNew = $OrderMaster->toArray();
            $OrderMaster->status = 'partially-cancelled';
            $OrderMaster->save();
            unset($OrderMasterNew['id']);
            // $OrderMasterNew['created_at'] = date("Y-m-d H:i:s");
            $OrderMasterNew['updated_at'] = date("Y-m-d H:i:s");
            $OrderMasterId = DB::table('order_masters')->insertGetId($OrderMasterNew);

            $OrderDetailsNew = array();
            $Coupon_percent = $Coupon_price = $total_service_price = $extra_bed_price = $total_room_price = $total_gst = 0;
            $OrderDetails = OrderDetail::where('order_master_id', $request->orderId)->orderBy('start_date', 'asc')->get();
            foreach ($OrderDetails as $key => $value) {
                if (in_array($value->service_item_id, $room_details)) {
                    $extra_bed_price += $value->total_extrabed_price;
                    $total_room_price += $value->total_room_price;
                    $total_gst += $value->tax_amount;
                    $total_service_price += $value->unit_total_price;
                    $Coupon_price += $value->coupon_amount;
                    $MasterInventory = MasterInventory::where(["date" => $value->start_date, 'room_id' => $value->service_item_id])->first();
                    if (!empty($MasterInventory)) {
                        $MasterInventory->total_available += 1;
                        $MasterInventory->total_booked -= 1;
                        if ($OrderMaster->status == 'completed') {
                            if ($OrderMaster->order_type == 'offline') {
                                $MasterInventory->total_offline_completed -= 1;
                            } else {
                                $MasterInventory->total_online_completed -= 1;
                            }
                        } else {
                            if ($OrderMaster->order_type == 'offline') {
                                $MasterInventory->total_offline_pending -= 1;
                            } else {
                                $MasterInventory->total_online_pending -= 1;
                            }
                        }
                        $MasterInventory->save();
                    }
                } else {
                    $temp = $value->toArray();
                    // $temp['created_at'] = date("Y-m-d H:i:s");
                    $temp['updated_at'] = date("Y-m-d H:i:s");
                    unset($temp['id']);
                    $temp['order_master_id'] = $OrderMasterId;
                    array_push($OrderDetailsNew, $temp);
                }
                OrderDetail::find($value->id)->update(['status' => 'partially-cancelled']);
            }
            OrderDetail::insert($OrderDetailsNew);

            $tot_rooms = $tot_guests = $tot_adults = $tot_child = $extra_guests = 0;
            foreach ($room_request as $key => $val) {
                if (in_array($val['id'], $room_details)) {
                    unset($room_request[$key]);
                } else {
                    $tot_adults += (int) $val['adult'];
                    $tot_child += (int) $val['child'];
                    $extra_guests += (int) $val['extra_bed'];
                }
            }
            $room_request = array_merge($room_request);
            $tot_rooms = count($room_request);
            $tot_guests = (int) $tot_adults + (int) $tot_child;
            foreach ($room_details as $val) {
                unset($Order_room_details[$val]);
            }
            $NewOrderMaster = OrderMaster::find($OrderMasterId);
            $NewOrderMaster->room_request = json_encode($room_request);
            $NewOrderMaster->room_details = json_encode($Order_room_details);
            $NewOrderMaster->room_slug = implode('~', array_keys($Order_room_details));
            $NewOrderMaster->total_room_category = count($Order_room_details);
            $NewOrderMaster->total_rooms = $tot_rooms;
            $NewOrderMaster->total_guests = $tot_guests;
            $NewOrderMaster->total_adults = $tot_adults;
            $NewOrderMaster->total_child = $tot_child;
            $NewOrderMaster->extra_guests = $extra_guests;

            $refund_amount = $total_room_price;
            $NewOrderMaster->extra_person_price -= $extra_bed_price;
            $NewOrderMaster->total_service_price -= $total_service_price;
            $NewOrderMaster->coupon_amount -= $Coupon_price;
            $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price - $NewOrderMaster->coupon_amount;

            //            if ($NewOrderMaster->coupon_amount > 0) {
            //                $Coupon = Coupon::where('coupon_code', $NewOrderMaster->coupon_code)->first();
            //                $Coupon_percent = $Coupon->coupon_amount;
            //                $NewOrderMaster->coupon_amount = round($NewOrderMaster->total_service_price * ($Coupon->coupon_amount / 100), 2);
            //                $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price - $NewOrderMaster->coupon_amount;
            //                $val1 = $total_room_price - $total_gst;
            //                $refund_amount -= ($val1 * ($Coupon->coupon_amount/100));
            //            } else {
            //                $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price;
            //            }
            $NewOrderMaster->tax_amount -= $total_gst;
            $NewOrderMaster->total_order_price = $NewOrderMaster->sub_total_price + $NewOrderMaster->tax_amount + $NewOrderMaster->service_charge;
            $NewOrderMaster->save();

            $RefundData = new CustomerRefund([
                'vendor_id' => $OrderMaster->vendor_id,
                'order_id' => $OrderMaster->order_id,
                'cancel_date' => date("Y-m-d"),
                'refund_amount' => $refund_amount,
                'customer_id' => $OrderMaster->customer_id,
                'payment_method' => $OrderMaster->payment_gateway,
                'service_type' => 'hotel',
                'order_date' => $OrderMaster->created_at,
                'paid_amount' => $OrderMaster->total_order_price,
                'refund_status' => 'processing'
            ]);
            $RefundData->save();
            OrderMaster::find($OrderMaster->id)->update(['refund_amount' => $refund_amount, 'refund_tax' => $total_gst, 'cancel_date' => date("Y-m-d H:i:s")]);

            $Vendor = User::find($NewOrderMaster->vendor_id);
            $MasterHotel = MasterHotel::find($NewOrderMaster->service_name_id);
            $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
            $Subject = $Message = '';
            if (!empty($HotelInvoice)) {
                $Subject = 'Order Adjustment - ' . $OrderMasterNew['service_name'] . ' - Booking ID - ' . $OrderMasterNew['invoice_id'];
                $room_html = '';
                $room_details = json_decode($NewOrderMaster->room_details, 1);
                foreach ($room_details as $value) {
                    $room_html .= $value['quantity'] . ' x ' . $value['room_name'] . ', ';
                }
                $room_html = trim($room_html, ', ');
                $check_date = date("M d Y", strtotime($NewOrderMaster->start_date)) . ' - ' . date("M d Y", strtotime($NewOrderMaster->end_date));

                $difference = strtotime(date("Y-m-d", strtotime($NewOrderMaster->end_date))) - strtotime(date("Y-m-d", strtotime($NewOrderMaster->start_date)));
                $totalNight = floor($difference / (60 * 60 * 24));

                $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                $customerGSTNo = (!empty($NewOrderMaster->gst_regd_no)) ? $NewOrderMaster->gst_regd_no : 'N/A';

                $OrderDeatil = OrderDetail::select('service_item_name', DB::raw('count(service_item_id) as totalRoom'), DB::raw('sum(service_item_id) as totQty'), DB::raw('sum(unit_total_price - total_extrabed_price) as totalRoomPrice'), DB::raw('sum(total_extrabed_price) as totextraBedPrice'), DB::raw('sum(extra_bed) as extraBed'))
                    ->where('order_master_id', $OrderMasterId)
                    ->groupBy('service_item_id')
                    ->get();
                $room_pricing = '';
                foreach ($OrderDeatil as $value) {
                    $rate = $value->totalRoomPrice / $value->totalRoom;
                    $roomQty = $value->totalRoom / $totalNight;

                    $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $NewOrderMaster->invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $NewOrderMaster->service_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->service_item_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totalRoomPrice, 2) . '</td></tr>';
                    if ($value->extraBed > 0) {
                        $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->extraBed . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice / $value->extraBed, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice, 2) . '</td></tr>';
                    }
                }

                $Message = "<p style='color:#000000;'>Dear " . $NewOrderMaster->customer_name . ",</p>";
                $Message .= "<p style='color:#000000;'>Your reservation booking at " . $NewOrderMaster->service_name . " for date [" . date("M d Y", strtotime($OrderMaster->start_date)) . " - " . date("M d Y", strtotime($OrderMaster->end_date)) . "] has been adjusted sucessfully.</p>";

                $recepient = $OrderMaster->customer_email;
                $User = User::find($OrderMaster->customer_id);
                if (!empty($User) && $User->access_type == 'agent') {
                    $recepient = $User->email;
                    $CustomerInvoice = EmailTemplate::where('ref_code', 'hotelAgentInvoice')->first();
                    if (!empty($CustomerInvoice)) {
                        $msg = str_replace(
                            array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~vendorLogo~", "~invoiceid~", "~orderdate~", "~hotelname~", "~roomdetails~", "~checkdate~", "~hotelemail~"),
                            array($this->site, $NewOrderMaster->customer_name, $NewOrderMaster->customer_phone, $NewOrderMaster->customer_email, $NewOrderMaster->customer_address1, $MasterHotel->real_address, $this->site . $Vendor->photo, $NewOrderMaster->invoice_id, date("M d Y h:i a", strtotime($NewOrderMaster->created_at)), $NewOrderMaster->service_name, $room_html, $check_date, $MasterHotel->contact_email),
                            $CustomerInvoice->source
                        );
                        Mail::to($OrderMaster->customer_email)->send(new \App\Mail\RegistrationMailUser($Message . $msg, $Subject));
                    }
                }
                $Message .= "<p style='color:#000000;'>An amount of &#8377;" . number_format($refund_amount, 2) . " will be refunded within 14 working days.</p>";
                $Message .= "<p style='color:#000000;'>For more login to <a href='" . $this->frontendUrl . "' target='_blank'>website</a> and check booking history.</p>";
                $Message .= "<p style='color:#000000;'>Thanks & Regards, <br>Odisha Tourism</p>";
                $Message .= str_replace(
                    array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~hotelemail~", "~vendorname~", "~hotelgst~", "~usergst~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~"),
                    array($this->site, $NewOrderMaster->customer_name, $NewOrderMaster->customer_phone, $NewOrderMaster->customer_email, $NewOrderMaster->customer_address1, $MasterHotel->real_address, $MasterHotel->contact_email, $Vendor->company, $hotelGSTNo, $customerGSTNo, $this->site . $Vendor->photo, date("M d Y h:i a", strtotime($NewOrderMaster->created_at)), $room_pricing, $NewOrderMaster->total_service_price, $NewOrderMaster->coupon_amount, $NewOrderMaster->sub_total_price, $NewOrderMaster->tax_amount, $NewOrderMaster->total_order_price, strtoupper($NewOrderMaster->payment_gateway), $NewOrderMaster->transaction_id, $NewOrderMaster->coupon_name),
                    $HotelInvoice->source
                );
                $service_mail = $MasterHotel->contact_email;
                OrderMaster::find($OrderMasterId)->update(['invoice' => $Message]);
            }

            $admin = User::where('role', 1)->first();
            $bcc = array($Vendor->email, $admin->email);
            if (!empty($service_mail)) {
                $bcc = array_merge($bcc, explode(',', $service_mail));
            }
            Mail::to($recepient)
                ->bcc($bcc)
                ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
            //            $admin = User::where('role', 1)->first();
            //
            //            Mail::to($OrderMaster->customer_email)
            //                    ->bcc([$Vendor->email, $admin->email])
            //                    ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));

            // parent::updateMmtInventory($NewOrderMaster->vendor_id, $NewOrderMaster->service_name_id);

            $responce['status'] = 1;
            $responce['message'] = 'Order placed successfully';
        } elseif ($request->request_type == 'change-room-quantity') {
            $room_details = $request->roomData;
            $OrderMaster = OrderMaster::find($request->orderId);
            $room_request = json_decode($OrderMaster->room_request, 1);
            $Order_room_details = json_decode($OrderMaster->room_details, 1);
            $OrderMasterNew = $OrderMaster->toArray();
            $OrderMaster->status = 'partially-cancelled';
            $OrderMaster->save();
            unset($OrderMasterNew['id']);
            // $OrderMasterNew['created_at'] = date("Y-m-d H:i:s");
            $OrderMasterNew['updated_at'] = date("Y-m-d H:i:s");
            $OrderMasterId = DB::table('order_masters')->insertGetId($OrderMasterNew);

            $OrderDetailsNew = array();
            $Coupon_percent = $Coupon_price = $total_service_price = $extra_bed_price = $total_room_price = $total_gst = 0;
            $OrderDetails = OrderDetail::where('order_master_id', $request->orderId)->orderBy('start_date', 'asc')->get();
            $order_details = array();
            foreach ($OrderDetails as $key => $value) {
                if (in_array($value->room_number, $room_details)) {
                    $extra_bed_price += $value->total_extrabed_price;
                    $total_room_price += $value->total_room_price;
                    $total_gst += $value->tax_amount;
                    $total_service_price += $value->unit_total_price;
                    $Coupon_price += $value->coupon_amount;
                    $MasterInventory = MasterInventory::where(["date" => $value->start_date, 'room_id' => $value->service_item_id])->first();
                    if (!empty($MasterInventory)) {
                        $MasterInventory->total_available += 1;
                        $MasterInventory->total_booked -= 1;
                        if ($OrderMaster->status == 'completed') {
                            if ($OrderMaster->order_type == 'offline') {
                                $MasterInventory->total_offline_completed -= 1;
                            } else {
                                $MasterInventory->total_online_completed -= 1;
                            }
                        } else {
                            if ($OrderMaster->order_type == 'offline') {
                                $MasterInventory->total_offline_pending -= 1;
                            } else {
                                $MasterInventory->total_online_pending -= 1;
                            }
                        }
                        $MasterInventory->save();
                    }
                } else {
                    $temp = $value->toArray();
                    // $temp['created_at'] = date("Y-m-d H:i:s");
                    $temp['updated_at'] = date("Y-m-d H:i:s");
                    unset($temp['id']);
                    $temp['order_master_id'] = $OrderMasterId;
                    array_push($OrderDetailsNew, $temp);
                }
                OrderDetail::find($value->id)->update(['status' => 'partially-cancelled']);
            }
            OrderDetail::insert($OrderDetailsNew);


            $NewOrderDetails = OrderDetail::select('room_number', 'service_item_id', 'service_item_name', 'total_adult', 'total_child', 'extra_bed', 'extra_bed_price', 'unit_total_price', 'service_item_quantity')->where('order_master_id', $OrderMasterId)->groupBy('room_number')->get()->toArray();
            $NewRoomRequest = $NewRoomDeatils = array();
            $tot_rooms = $tot_guests = $tot_adults = $tot_child = $extra_guests = 0;
            foreach ($NewOrderDetails as $key => $val) {
                $tot_adults += (int) $val['total_adult'];
                $tot_child += (int) $val['total_child'];
                $extra_guests += (int) $val['extra_bed'];
                array_push($NewRoomRequest, array(
                    "id" => $val['service_item_id'],
                    "quantity" => 1,
                    "extra_bed" => $val['extra_bed'],
                    "extra_bed_price" => $val['extra_bed_price'],
                    "adult" => $val['total_adult'],
                    "child" => $val['total_child'],
                    "name" => $val['service_item_name'],
                    "total_price" => $val['unit_total_price'],
                    "unit_price" => $val['unit_total_price']
                ));
            }
            $tot_rooms = count($NewOrderDetails);
            $tot_guests = (int) $tot_adults + (int) $tot_child;
            foreach ($NewRoomRequest as $vals) {
                if (array_key_exists($vals['id'], $NewRoomDeatils)) {
                    $NewRoomDeatils[$vals['id']]['quantity'] += 1;
                } else {
                    $NewRoomDeatils[$vals['id']] = array(
                        'room_name' => $vals['name'],
                        'quantity' => 1
                    );
                }
            }

            $NewOrderMaster = OrderMaster::find($OrderMasterId);
            $NewOrderMaster->room_request = json_encode($NewRoomRequest);
            $NewOrderMaster->room_details = json_encode($NewRoomDeatils);
            $NewOrderMaster->room_slug = implode('~', array_keys($NewRoomDeatils));
            $NewOrderMaster->total_room_category = count($NewRoomDeatils);
            $NewOrderMaster->total_rooms = $tot_rooms;
            $NewOrderMaster->total_guests = $tot_guests;
            $NewOrderMaster->total_adults = $tot_adults;
            $NewOrderMaster->total_child = $tot_child;
            $NewOrderMaster->extra_guests = $extra_guests;
            $NewOrderMaster->extra_person_price -= $extra_bed_price;
            $NewOrderMaster->total_service_price -= $total_service_price;
            $NewOrderMaster->coupon_amount -= $Coupon_price;
            $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price - $NewOrderMaster->coupon_amount;
            $refund_amount = $total_room_price;
            //            if ($NewOrderMaster->coupon_amount > 0) {
            //                $Coupon = Coupon::where('coupon_code', $NewOrderMaster->coupon_code)->first();
            //                $Coupon_percent = $Coupon->coupon_amount;
            //                $NewOrderMaster->coupon_amount = round($NewOrderMaster->total_service_price * ($Coupon->coupon_amount / 100), 2);
            //                $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price - $NewOrderMaster->coupon_amount;
            //                $val1 = $total_room_price - $total_gst;
            //                $refund_amount -= ($val1 * ($Coupon->coupon_amount/100));
            //            } else {
            //                $NewOrderMaster->sub_total_price = $NewOrderMaster->total_service_price;
            //            }
            $NewOrderMaster->tax_amount -= $total_gst;
            $NewOrderMaster->total_order_price = $NewOrderMaster->sub_total_price + $NewOrderMaster->tax_amount + $NewOrderMaster->service_charge;
            $NewOrderMaster->save();

            $RefundData = new CustomerRefund([
                'vendor_id' => $OrderMaster->vendor_id,
                'order_id' => $OrderMaster->order_id,
                'cancel_date' => date("Y-m-d"),
                'refund_amount' => $refund_amount,
                'customer_id' => $OrderMaster->customer_id,
                'payment_method' => $OrderMaster->payment_gateway,
                'service_type' => 'hotel',
                'order_date' => $OrderMaster->created_at,
                'paid_amount' => $OrderMaster->total_order_price,
                'refund_status' => 'processing'
            ]);
            $RefundData->save();
            OrderMaster::find($OrderMaster->id)->update(['refund_amount' => $refund_amount, 'refund_tax' => $total_gst, 'cancel_date' => date("Y-m-d H:i:s")]);

            $Vendor = User::find($NewOrderMaster->vendor_id);
            $MasterHotel = MasterHotel::find($NewOrderMaster->service_name_id);
            $HotelInvoice = EmailTemplate::where('ref_code', 'hotelInvoice')->first();
            $Subject = $Message = '';
            if (!empty($HotelInvoice)) {
                $Subject = 'Order Adjustment - ' . $OrderMasterNew['service_name'] . ' - Booking ID - ' . $OrderMasterNew['invoice_id'];
                $room_html = '';
                $room_details = json_decode($NewOrderMaster->room_details, 1);
                foreach ($room_details as $value) {
                    $room_html .= $value['quantity'] . ' x ' . $value['room_name'] . ', ';
                }
                $room_html = trim($room_html, ', ');
                $check_date = date("M d Y", strtotime($NewOrderMaster->start_date)) . ' - ' . date("M d Y", strtotime($NewOrderMaster->end_date));

                $difference = strtotime(date("Y-m-d", strtotime($NewOrderMaster->end_date))) - strtotime(date("Y-m-d", strtotime($NewOrderMaster->start_date)));
                $totalNight = floor($difference / (60 * 60 * 24));

                $hotelGSTNo = (!empty($MasterHotel->gst_number)) ? $MasterHotel->gst_number : 'N/A';
                $customerGSTNo = (!empty($NewOrderMaster->gst_regd_no)) ? $NewOrderMaster->gst_regd_no : 'N/A';

                $OrderDeatil = OrderDetail::select('service_item_name', DB::raw('count(service_item_id) as totalRoom'), DB::raw('sum(service_item_id) as totQty'), DB::raw('sum(unit_total_price - total_extrabed_price) as totalRoomPrice'), DB::raw('sum(total_extrabed_price) as totextraBedPrice'), DB::raw('sum(extra_bed) as extraBed'))
                    ->where('order_master_id', $OrderMasterId)
                    ->groupBy('service_item_id')
                    ->get();
                $room_pricing = '';
                foreach ($OrderDeatil as $value) {
                    $rate = $value->totalRoomPrice / $value->totalRoom;
                    $roomQty = $value->totalRoom / $totalNight;

                    $room_pricing .= '<tr><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $NewOrderMaster->invoice_id . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $NewOrderMaster->service_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->service_item_name . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $roomQty . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($rate, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totalRoomPrice, 2) . '</td></tr>';
                    if ($value->extraBed > 0) {
                        $room_pricing .= '<tr><td align="center" valign="middle" colspan="2" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000"></td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">Extra Person</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $check_date . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . $value->extraBed . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice / $value->extraBed, 2) . '</td><td align="center" valign="middle" style="color:#000;border-right:1px solid #000; border-bottom:1px solid #000">' . number_format($value->totextraBedPrice, 2) . '</td></tr>';
                    }
                }

                $Message = "<p style='color:#000000;'>Dear " . $NewOrderMaster->customer_name . ",</p>";
                $Message .= "<p style='color:#000000;'>Your reservation booking at " . $NewOrderMaster->service_name . " for date [" . date("M d Y", strtotime($OrderMaster->start_date)) . " - " . date("M d Y", strtotime($OrderMaster->end_date)) . "] has been adjusted sucessfully.</p>";

                $recepient = $OrderMaster->customer_email;
                $User = User::find($OrderMaster->customer_id);
                if (!empty($User) && $User->access_type == 'agent') {
                    $recepient = $User->email;
                    $CustomerInvoice = EmailTemplate::where('ref_code', 'hotelAgentInvoice')->first();
                    if (!empty($CustomerInvoice)) {
                        $msg = str_replace(
                            array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~vendorLogo~", "~invoiceid~", "~orderdate~", "~hotelname~", "~roomdetails~", "~checkdate~", "~hotelemail~"),
                            array($this->site, $NewOrderMaster->customer_name, $NewOrderMaster->customer_phone, $NewOrderMaster->customer_email, $NewOrderMaster->customer_address1, $MasterHotel->real_address, $this->site . $Vendor->photo, $NewOrderMaster->invoice_id, date("M d Y h:i a", strtotime($NewOrderMaster->created_at)), $NewOrderMaster->service_name, $room_html, $check_date, $MasterHotel->contact_email),
                            $CustomerInvoice->source
                        );
                        Mail::to($OrderMaster->customer_email)->send(new \App\Mail\RegistrationMailUser($Message . $msg, $Subject));
                    }
                }

                $Message .= "<p style='color:#000000;'>An amount of &#8377;" . number_format($refund_amount, 2) . " will be refunded within 14 working days.</p>";
                $Message .= "<p style='color:#000000;'>For more login to <a href='" . $this->frontendUrl . "' target='_blank'>website</a> and check booking history.</p>";
                $Message .= "<p style='color:#000000;'>Thanks & Regards, <br>Odisha Tourism</p>";
                $Message .= str_replace(
                    array("~otdcLogo~", "~username~", "~usermobile~", "~usermail~", "~useraddress~", "~hoteladdress~", "~hotelemail~", "~vendorname~", "~hotelgst~", "~usergst~", "~vendorLogo~", "~orderdate~", "~roomfeesdetails~", "~totalserviceprice~", "~couponamount~", "~subtotal~", "~gst~", "~ordertotal~", "~paymentmethod~", "~txnid~", "~couponname~"),
                    array($this->site, $NewOrderMaster->customer_name, $NewOrderMaster->customer_phone, $NewOrderMaster->customer_email, $NewOrderMaster->customer_address1, $MasterHotel->real_address, $MasterHotel->contact_email, $Vendor->company, $hotelGSTNo, $customerGSTNo, $this->site . $Vendor->photo, date("M d Y h:i a", strtotime($NewOrderMaster->created_at)), $room_pricing, $NewOrderMaster->total_service_price, $NewOrderMaster->coupon_amount, $NewOrderMaster->sub_total_price, $NewOrderMaster->tax_amount, $NewOrderMaster->total_order_price, strtoupper($NewOrderMaster->payment_gateway), $NewOrderMaster->transaction_id, $NewOrderMaster->coupon_name),
                    $HotelInvoice->source
                );
                $service_mail = $MasterHotel->contact_email;
                OrderMaster::find($OrderMasterId)->update(['invoice' => $Message]);
            }

            $admin = User::where('role', 1)->first();
            $bcc = array($Vendor->email, $admin->email);
            if (!empty($service_mail)) {
                $bcc = array_merge($bcc, explode(',', $service_mail));
            }
            Mail::to($recepient)
                ->bcc($bcc)
                ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
            //            $admin = User::where('role', 1)->first();
            //            Mail::to($OrderMaster->customer_email)
            //                    ->bcc([$Vendor->email, $admin->email])
            //                    ->send(new \App\Mail\RegistrationMailUser($Message, $Subject));

            // parent::updateMmtInventory($NewOrderMaster->vendor_id, $NewOrderMaster->service_name_id);

            $responce['status'] = 1;
            $responce['message'] = 'Order placed successfully';
        }
        echo json_encode($responce);
        exit;
    }

    public function manageHotelInventory()
    {
        if (!(parent::checkViewPrivilege(68))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');

        return view('hotels.manage-inventory', compact('MasterHotel'));
    }

    public function getMasterHotel(Request $request)
    {

        $aColumns = array('date', 'hotel_id', 'room_id', 'initial_quantity', 'total_available', 'total_booked', 'total_blocked');
        $sIndexColumn = "id";
        $sTable = "master_inventory";
        /*
         * Paging
         */
        $sLimit = "";
        if (isset($_POST['start']) && $_POST['length'] != '-1') {
            $sLimit = "LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
        }
        /*
         * Ordering
         */
        $sOrder = "";
        if (isset($_POST['order'])) {
            $sOrder = "ORDER BY ";
            for ($i = 0; $i < intval(count($_POST['order'])); $i++) {
                if ($_POST['columns'][$_POST['order'][$i]['column']]['orderable'] == "true") {
                    $sOrder .= "`" . $aColumns[intval($_POST['order'][$i]['column'])] . "` " .
                        ($_POST['order'][$i]['dir'] === 'asc' ? 'asc' : 'desc') . ", ";
                }
            }
            $sOrder = substr_replace($sOrder, "", -2);
            if ($sOrder == "ORDER BY") {
                $sOrder = "";
            }
        }
        /*
         * Filtering
         * NOTE this does not match the built-in DataTables filtering which does it
         * word by word on any field. It's possible to do here, but concerned about efficiency
         * on very large tables, and MySQL's regex functionality is very limited
         */
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $sWhere = 'WHERE `vendor_id` = ' . $vender_id;
        if (!empty($_POST['searchValue1']) || !empty($_POST['searchValue2'])  || !empty($_POST['searchValue3'])) {
            $condition1 = '';
            $condition2 = '';
            $condition3 = '';
            if (!empty($_POST['searchValue1'])) {
                $_POST['searchValue1'] = parent::cleanString($_POST['searchValue1']);
                $condition1 .= ' AND hotel_id = "' . $_POST['searchValue1'] . '"';
            }
            if (!empty($_POST['searchValue2'])) {
                $check_date = explode(' - ', $_POST['searchValue2']);
                $start = date("Y-m-d", strtotime($check_date[0]));
                $end = date("Y-m-d", strtotime($check_date[1]));
                $condition2 .= ' AND date between "' . $start . '" AND "' . $end . '"';
            }
            if (!empty($_POST['searchValue3'])) {
                $_POST['searchValue3'] = parent::cleanString($_POST['searchValue3']);
                $condition3 .= ' AND room_id = "' . $_POST['searchValue3'] . '"';
            } else {
                $HotelRoom = HotelRoom::where(['hotel_id' => $_POST['searchValue1'], 'status' => 'publish'])->pluck('id')->toArray();
                if (!empty($HotelRoom)) {
                    $condition3 .= ' AND room_id in (' . implode(',', $HotelRoom) . ')';
                }
            }
            $sWhere .= $condition1 . $condition2 . $condition3;
        }
        if (isset($_POST['search']['value']) && $_POST['search']['value'] != "") {
            $sWhere .= " AND (";
            for ($i = 0; $i < count($aColumns); $i++) {
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['search']['value'] . "%' OR ";
            }
            $sWhere = substr_replace($sWhere, "", -3);
            $sWhere .= ')';
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($_POST['bSearchable_' . $i]) && $_POST['bSearchable_' . $i] == "true" && $_POST['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere = "WHERE ";
                } else {
                    $sWhere .= " AND ";
                }
                $sWhere .= "`" . $aColumns[$i] . "` LIKE '%" . $_POST['sSearch_' . $i] . "%' ";
            }
        }

        /*
         * SQL queries
         * Get data to display
         */
        $sQuery = "SELECT SQL_CALC_FOUND_ROWS *  FROM $sTable $sWhere $sOrder $sLimit";
        //        echo $sQuery;exit;
        $rResult = DB::select($sQuery);

        /* Data set length after filtering */
        $sQuery = "SELECT FOUND_ROWS() as totalrow";
        $aResultFilterTotal = DB::select($sQuery);
        $iFilteredTotal = $aResultFilterTotal[0]->totalrow;
        /* Total data set length */
        $sQuery = "SELECT COUNT(`" . $sIndexColumn . "`) as countindex FROM $sTable $sWhere";
        $aResultTotal = DB::select($sQuery);
        $iTotal = $aResultTotal[0]->countindex;

        /*
         * Output
         */
        $output = array(
            "draw" => intval($_POST['draw']),
            "recordsTotal" => $iTotal,
            "recordsFiltered" => $iFilteredTotal,
            "data" => array()
        );
        $MasterHotel = MasterHotel::pluck('name', 'id');
        $HotelRoom = HotelRoom::pluck('title', 'id');

        foreach ($rResult as $aRow) {
            $row = array();

            $BlockedHotels = BlockedHotel::where('hotel_id', $aRow->hotel_id)
                ->where('block_date', date("y-m-d", strtotime($aRow->date)))
                ->WhereRaw("find_in_set('" . $aRow->room_id . "',rooms)")
                ->get()->toArray();
            $blockStatus = (!empty($BlockedHotels)) ? 1 : 0;

            $row[] = ($blockStatus == 0) ? date("d M Y", strtotime($aRow->date)) : '<span class="bg-danger">' . date("d M Y", strtotime($aRow->date)) . '</span>';
            $row[] = ($blockStatus == 0) ? $MasterHotel[$aRow->hotel_id] : '<span class="bg-danger">' . $MasterHotel[$aRow->hotel_id] . '</span>';
            $row[] = ($blockStatus == 0) ? $HotelRoom[$aRow->room_id] : '<span class="bg-danger">' . $HotelRoom[$aRow->room_id] . '</span>';
            $row[] = ($blockStatus == 0) ? '<a href="javascript:void(0)" class="change-qty" title="Click to change quantity" data-toggle="modal" data-target="#changeQtyModal" data-available="' . $aRow->total_available . '" data-id="' . $aRow->id . '" data-qty="' . $aRow->initial_quantity . '">' . $aRow->initial_quantity . '</a>' : '<span class="bg-danger">' . $aRow->initial_quantity . '</span>';
            $row[] = ($blockStatus == 0) ? $aRow->total_available : '<span class="bg-danger">' . $aRow->total_available . '</span>';
            $row[] = ($blockStatus == 0) ? $aRow->total_booked : '<span class="bg-danger">' . $aRow->total_booked . '</span>';
            $row[] = ($blockStatus == 0) ? ($aRow->total_blocked > 0) ? '<a href="javascript:void(0)" class="release-qty" title="Click to release quantity" data-toggle="modal" data-target="#changeBlockModal" data-blocked="' . $aRow->total_blocked . '" data-id="' . $aRow->id . '">' . $aRow->total_blocked . '</a>' : $aRow->total_blocked : '<span class="bg-danger">' . $aRow->total_blocked . '</span>';

            $output['data'][] = $row;
        }
        echo json_encode($output);
        exit;
    }

    public function modifyHotelInventory()
    {
        if (!(parent::checkWritePrivilege(68))) {
            Session::flash('success', 'You are not autherised to do this operation.');
            return redirect()->back();
        }
        $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
        $MasterHotelQuery = MasterHotel::where('status', 'publish')->where('vender_id', $vender_id);
        if ((Auth::user()->role == 3)) {
            $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
            if (!empty($SubuserAccess)) {
                $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('name', 'ASC')->pluck('name', 'id');
        $hotelHtml = '';
        foreach ($MasterHotel as $key => $value) {
            $hotelHtml .= '<option value="' . $key . '">' . $value . '</option>';
        }

        return view('hotels.modify-hotel-inventory', compact('MasterHotel', 'hotelHtml'));
    }

    public function modifyInventoryRequest(Request $request)
    {
        $validate = Validator::make($request->all(), [
            'hotel_id' => 'required|numeric',
            'room_id' => 'required|numeric',
            'block_date' => 'required|string',
            'operation' =>  'required|string',
            'quantity' => 'required|numeric|min:1'
        ]);
        if ($validate->fails()) {
            $errors = $validate->errors();
            return Redirect::to('modify-hotel-inventory')->withErrors($validate)->withInput();
        } else {
            $block_date = explode(" - ", $request->block_date);
            $start_date = date("Y-m-d", strtotime($block_date['0']));
            $end_date = date("Y-m-d", strtotime($block_date['1']));
            $OrderData = MasterInventory::where('room_id', $request->room_id)
                ->whereBetween('date', [$start_date, $end_date])
                ->get();
            if (!empty($OrderData)) {
                $MasterHotel = MasterHotel::find($request->hotel_id);
                if (!empty($MasterHotel)) {
                    $HotelRoom = HotelRoom::find($request->room_id);
                    $status = 0;
                    foreach ($OrderData as $value) {
                        $MasterInventory = MasterInventory::where(['room_id' => $request->room_id, 'date' => $value->date])->first();
                        if (!empty($MasterInventory)) {
                            if ($request->operation == 'increase') {
                                $MasterInventory->total_available += $request->quantity;
                                $MasterInventory->initial_quantity += $request->quantity;
                            } elseif ($request->operation == 'decrease') {
                                $block_qty = ($MasterInventory->total_available >= $request->quantity) ? $request->quantity : $MasterInventory->total_available;
                                $MasterInventory->initial_quantity -= $block_qty;
                                $MasterInventory->total_available -= $block_qty;
                            }
                            if ($MasterInventory->save()) {
                                $status = 1;
                                $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $MasterInventory->date])
                                                ->whereRaw("find_in_set('". $HotelRoom->id ."',rooms)")
                                                ->first();
                                if (!empty($MasterHotel->mmt_hotel_id) && !empty($HotelRoom->mmt_room_id)) {

                                    $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                            ->where('block_date', $MasterInventory->date)
                                            ->where('rooms', $MasterInventory->room_id)
                                            ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                            ->get()->toArray();
                                    $closed = 'false';
                                    if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                        $closed = "true";
                                    }
                                    $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                                <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                    <AvailRateUpdate locatorID="1">
                                                        <DateRange from="'. $value->date . '" to="' . $value->date .'"/>
                                                        <Availability code="'. $HotelRoom->mmt_room_id .'" count="'. $MasterInventory->total_available .'" closed="'. $closed .'" />
                                                    </AvailRateUpdate>
                                                </AvailRateUpdateRQ>';
                                    DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->mmt_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");

                                    DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->yatra_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                                }
                                if (!empty($MasterHotel->ctp_hotel_id) && !empty($HotelRoom->ctp_room_id)) {
                                    $closed = "Open";
                                    $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                    ->where('block_date', $MasterInventory->date)
                                                    ->where('rooms', $MasterInventory->room_id)
                                                    ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                                    ->get()->toArray();
                                    if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                        $closed = "Close";
                                    }
                                    $InvRateplanData = CtpRatePlans::where(['room_type_code' => $HotelRoom->ctp_room_id])->first();
                                    if (!empty($InvRateplanData)) {
                                        // Availability
                                        $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                    <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                        <AvailStatusMessage BookingLimit="'. $MasterInventory->total_available .'">
                                                            <StatusApplicationControl Start="'. $value->date .'" End="'. $value->date .'" InvTypeCode="'. $HotelRoom->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                            <RestrictionStatus Status="'. $closed .'" />
                                                        </AvailStatusMessage>
                                                    </AvailStatusMessages>
                                                </OTA_HotelAvailNotifRQ>';
                                        DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('manage_inventory', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $HotelRoom->id ."', '". $HotelRoom->ctp_room_id . "', '". $Xml ."', '0', '". date('Y-m-d H:i:s') ."', 'inventory', '". $MasterInventory->total_available ."', '". $MasterInventory->date ."')");
                                    }
                                }
                            }
                        }
                    }
                    if ($status == 1) {
                        Session::flash('success', 'Hotel inventory updated successfully.');
                        return Redirect::to('manage-hotel-inventory');
                    } else {
                        Session::flash('success', 'Unable to block room. please try again.');
                        return Redirect::to('modify-hotel-inventory');
                    }
                } else {
                    Session::flash('success', 'Unable to block room. please try again.');
                    return Redirect::to('modify-hotel-inventory');
                }
            } else {
                Session::flash('success', 'Unable to block room.');
                return Redirect::to('modify-hotel-inventory');
            }
        }
    }

    public function hotelMisReport()
    {
        if (!(parent::checkViewPrivilege(71))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = 0;
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();
        $hotelIds = array_keys($MasterHotel);

        $start_date = date("Y-m-d");
        if ($vender_id == 3) { $start_date = $this->ecoInventoryDate; }
        $end_date = date('Y-m-d', strtotime($start_date . ' +120 days'));
        if (isset($_GET['check_date'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
        }
        $MisData = array();
        $AllAvailable = $AllBooked = 0;
        foreach ($MasterHotel as $key => $value) {
            $HotelRoom = HotelRoom::select(DB::raw('SUM(quantity) AS totRoom'))->where(['hotel_id' => $key, 'status' => 'publish'])->first();
            if (!empty($HotelRoom->totRoom)) {
                $MisData['hotels'][$value] = $HotelRoom->totRoom;
            } else {
                $MisData['hotels'][$value] = 0;
            }

            $MasterInventory = MasterInventory::select('date', DB::raw('SUM(total_booked) as totalBook'))
                ->where('hotel_id', $key)
                ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                ->groupBy('date')
                ->pluck('totalBook', 'date');
            foreach ($MasterInventory as $dates => $qty) {
                if (empty($MisData['data'][$dates])) {
                    foreach ($hotelIds as $hids) {
                        $MisData['data'][$dates][$hids] = 0;
                    }
                }
                $MisData['data'][$dates][$key] = $qty;
            }
            if (!isset($MisData['data'])) {
                $MisData['data'] = [];
            }
            ksort($MisData['data']);
            $TotalInventory = MasterInventory::select(DB::raw('SUM(total_booked) as totalBook'), DB::raw('SUM(initial_quantity) as totalAvailable'))
                ->where('hotel_id', $key)
                ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                ->first();
            if (!empty($TotalInventory)) {
                $MisData['totBooked'][$key] = !is_null($TotalInventory->totalBook) ? $TotalInventory->totalBook : 0;
                $MisData['totAvailable'][$key] = !is_null($TotalInventory->totalAvailable) ? $TotalInventory->totalAvailable : 0;
                $MisData['occupancy'][$key] = ($TotalInventory->totalBook != 0 && $TotalInventory->totalAvailable != 0) ? round(($TotalInventory->totalBook / $TotalInventory->totalAvailable) * 100, 2) : 0;
            } else {
                $MisData['totBooked'][$key] = 0;
                $MisData['totAvailable'][$key] = 0;
                $MisData['occupancy'][$key] = 0;
            }
            $AllAvailable += $MisData['totAvailable'][$key];
            $AllBooked += $MisData['totBooked'][$key];

        }
        $GrandOccPercent = ($AllAvailable != 0 && $AllBooked != 0) ? round(($AllBooked / $AllAvailable) * 100, 2) : 0;
        $MisData['grandBooked'] = $AllBooked;
        $MisData['grandOcc'] = $GrandOccPercent;
        // echo "<pre>";print_r($MisData);exit;
        return view('hotels.hotel-mis-report', compact('MisData', 'MasterHotel', 'start_date', 'end_date'));
    }

    public function hotelRoomNightReport()
    {
        if (!(parent::checkViewPrivilege(94))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = 0;
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();

        $start_date = date("Y-m-d", strtotime('- 30 Days'));
        if ($vender_id == 3) {
            $start_date = $this->ecoStartDate;
        }
        $end_date = date("Y-m-d");
        if (isset($_GET['check_date'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
        }
        $difference = strtotime($end_date) - strtotime($start_date);
        $days = ($start_date == $end_date) ? 1 : round($difference / (60 * 60 * 24));

        $MisData = array();
        $AllAvailable = $AllBooked = 0;
        foreach ($MasterHotel as $key => $value) {
            for($i = 0; $i <= $days; $i++) {
                $checkDate = date("Y-m-d", strtotime($start_date .' + '. $i .' days'));
                $OrderMaster = OrderMaster::select(DB::raw("SUM(DATEDIFF(end_date, start_date) * total_rooms)as totBook"))
                            ->where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                            ->where('created_at', 'like', $checkDate .'%')
                            // ->groupBy(DB::raw("DATE_FORMAT(created_at, '%Y-%M-%d')"))
                            ->first();
                $MisData['data'][$checkDate][$key] = 0;
                if (!empty($OrderMaster)) {
                    $MisData['data'][$checkDate][$key] = $OrderMaster->totBook;
                }
                $MmtOrderMaster = DB::table("mmt_order_masters")->select(DB::raw("SUM(NumberOfNights * total_rooms)as totBook"))
                            ->where(['service_name_id' => $key, 'status' => 'confirmed'])
                            ->where('booking_date', 'like', $checkDate .'%')
                            ->first();

                if (!empty($MmtOrderMaster)) {
                    $MisData['data'][$checkDate][$key] += $MmtOrderMaster->totBook;
                }
            }
            $totalBook = 0;
            $totalOrderMaster = OrderMaster::select(DB::raw("SUM(DATEDIFF(end_date, start_date) * total_rooms)as totBook"))
                        ->where(['service_name_id' => $key, 'service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                        ->whereBetween('created_at', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                        ->first();
            if (!empty($totalOrderMaster->totBook)) {
                $totalBook = $totalOrderMaster->totBook;
            }

            $totalMmtOrder = DB::table("mmt_order_masters")->select(DB::raw("SUM(NumberOfNights * total_rooms)as totBook"))
                        ->where(['service_name_id' => $key, 'status' => 'confirmed'])
                        ->whereBetween('booking_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                        ->first();
            if (!empty($totalMmtOrder->totBook)) {
                $totalBook += $totalMmtOrder->totBook;
            }
            $MisData['total'][$key] = $totalBook;
            $MisData['hotels'][] = $value;
        }
        $MisData['grandTotal'] = array_sum(array_values($MisData['total']));
        // echo "<pre>";print_r($MisData);exit;
        return view('hotels.hotel-room-night-report', compact('MisData', 'MasterHotel', 'start_date', 'end_date'));
    }

    public function hotelPaxReport()
    {
        if (!(parent::checkViewPrivilege(95))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();

        $start_date = date("Y-m-d");
        $end_date = date("Y-m-d", strtotime('+ 30 Days'));
        if (isset($_GET['check_date'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
        }
        $difference = strtotime($end_date) - strtotime($start_date);
        $days = ($start_date == $end_date) ? 1 : round($difference / (60 * 60 * 24));

        $MisData = array();
        $totalData = array_map(function ($val) {
            return ['totalTents' => 0, 'totalPax' => 0];
        }, $MasterHotel);
        $totalTent = $totalPax = 0;$PaxData = array();
        for($i = 0; $i <= $days; $i++) {
            $pax = $tents = 0;
            $checkDate = date("Y-m-d", strtotime($start_date .' + '. $i .' days'));
            $mData = array_map(function ($val) {
                return ['tents' => 0, 'pax' => 0];
            }, $MasterHotel);

            $OrderMaster = OrderMaster::where(['service_type' => 'hotel', 'status' => 'completed', 'payment_status' => 'success'])
                        ->whereIn('service_name_id', array_keys($MasterHotel))
                        ->where('start_date', '<=', $checkDate)
                        ->where('end_date', '>', $checkDate)
                        ->orderBy('service_name_id')
                        ->get();
            if (!empty($OrderMaster)) {
                foreach ($OrderMaster as $val) {
                    $room_request = json_decode($val->room_request, 1);
                    $pax = $tents = 0;
                    foreach ($room_request as $roomno) {
                        $HotelRoom = HotelRoom::find($roomno['id']);
                        if ($roomno['child'] > 0) {
                            if ($roomno['child'] < $HotelRoom->children) {
                                $pax += $roomno['adult'];
                            } else {
                                $pax += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                            }
                        } else {
                            $pax += $roomno['adult'];
                        }
                    }
                    $mData[$val->service_name_id]['tents'] += $val->total_rooms;
                    $mData[$val->service_name_id]['pax'] += $pax;
                    $totalData[$val->service_name_id]['totalTents'] += $val->total_rooms;
                    $totalData[$val->service_name_id]['totalPax'] += $pax;
                }
            }
            $MmtOrderMaster = DB::table("mmt_order_masters")->where(['status' => 'confirmed'])
                            ->whereIn('service_name_id', array_keys($MasterHotel))
                            ->where('start_date', '<=', $checkDate)
                            ->where('end_date', '>', $checkDate)
                            ->orderBy('service_name_id')
                            ->get();
            if (!empty($MmtOrderMaster)) {
                foreach ($MmtOrderMaster as $val) {
                    $pax = $tents = 0;
                    $HotelRoom = HotelRoom::where('mmt_room_id', $val->RoomTypeCode)->first();
                    $room_response = json_decode($val->response, 1);
                    $room_request = $room_response['Booking']['RoomStay']['Room'];
                    if ($val->total_rooms > 1) {
                        foreach ($room_request as $roomno) {
                            $add_child = 0;
                            if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                if (!empty($filter_res)) { $add_child = count($filter_res); }
                            } elseif (isset($roomno['Age'])) {
                                $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                            }
                            if ($roomno['Child'] > 0) {
                                if ($roomno['Child'] < $HotelRoom->children) {
                                    $pax += $roomno['Adult'] + $add_child;
                                } else {
                                    $pax += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                }
                            } else {
                                $pax += $roomno['Adult'];
                            }
                        }
                    } else {
                        if ($val->total_child > 0) {
                            $add_child = 0;
                            if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                if (!empty($filter_res)) { $add_child = count($filter_res); }
                            } elseif (isset($room_request['Age'])) {
                                $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                            }
                            $pax += ($val->total_adults + $val->total_child + $add_child) - $HotelRoom->children;
                        } else {
                            $pax += $val->total_adults;
                        }
                    }
                    $mData[$val->service_name_id]['tents'] += $val->total_rooms;
                    $mData[$val->service_name_id]['pax'] += $pax;
                    $totalData[$val->service_name_id]['totalTents'] += $val->total_rooms;
                    $totalData[$val->service_name_id]['totalPax'] += $pax;
                }
            }
            $MisData['data'][$checkDate] = $mData;
        }
        $MisData['total'] = $totalData;
        $MisData['hotels'] = array_values($MasterHotel);
        // echo "<pre>";print_r($MisData);exit;
        return view('hotels.hotel-pax-report', compact('MisData', 'MasterHotel', 'start_date', 'end_date'));
    }

    public function hotelGstReport()
    {
        if (!(parent::checkViewPrivilege(97))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = 0;
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->orderBy('id', 'ASC')->pluck('name', 'id')->toArray();

        $start_date = date("Y-m-01");
        $end_date = date("Y-m-t");
        $date_type = 'OD.start_date';
        $gst_percent = '0';
        $hotelId = 0;
        $hotelList = array();
        if (isset($_GET['report_type']) || isset($_GET['check_date']) || isset($_GET['gst_percent']) || isset($_GET['hotel_id'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
            $date_type = 'OD.'. $_GET['report_type'];
            $gst_percent = $_GET['gst_percent'];
            if ($_GET['hotel_id'] != 0) {
                $hotelId = $_GET['hotel_id'];
                $hotelList[$_GET['hotel_id']] = $MasterHotel[$_GET['hotel_id']];
            } else {
                $hotelList = $MasterHotel;
            }
        } else {
            $hotelList = $MasterHotel;
        }
        // echo "<pre>";print_r($hotelList);exit;
        $MisData = array();
        $GSTDataQuery = DB::table('order_details AS OD')
                    ->join('order_masters AS OM', 'OD.order_master_id', '=', 'OM.id')
                    ->select('OM.invoice_id', 'OM.invoice_serial', 'OD.service_name', 'OD.service_item_name', 'OD.start_date', 'OD.end_date', 'OM.created_at', DB::raw('(OD.unit_total_price - OD.coupon_amount) AS sub_toal') , 'OD.tax_percentage', 'OD.tax_amount', 'OD.total_room_price')
                    ->where(['OD.service_type' => 'hotel',  'OM.status' => 'completed', 'OM.payment_status' => 'success'])
                    ->whereIn('OD.service_name_id', array_keys($hotelList))
                    ->whereBetween($date_type, [$start_date .' 00:00:00', $end_date .' 23:59:59']);
        if ($vender_id != 0) {
            $GSTDataQuery->where('OM.vendor_id', $vender_id);
        }
        if ($gst_percent != '0') {
            $GSTDataQuery->where('OD.tax_percentage', $gst_percent);
        }
        $MisData = $GSTDataQuery->get()->toArray();

        // echo "<pre>";print_r($GSTData);exit;
        return view('hotels.hotel-gst-report', compact('MisData', 'MasterHotel', 'start_date', 'end_date', 'date_type', 'gst_percent', 'hotelId'));
    }

    public function hotelBookingCountReport()
    {
        if (!(parent::checkViewPrivilege(91))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        $vender_id = 0;
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $bookFrom = 'all';
        $select = 'SUM(total_booked) AS totBook';
        $start_date = date("Y-m-d");
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();
        $HotelList = array();
        if (isset($_GET['hotel_id']) && isset($_GET['check_date']) && isset($_GET['book_from'])) {
            $HotelList[$_GET['hotel_id']] = $MasterHotel[$_GET['hotel_id']];
            $start_date = date("Y-m-d", strtotime($_GET['check_date']));
            $bookFrom = $_GET['book_from'];
            if ($bookFrom == 'online') {
                $select = '(SUM(total_booked) - SUM(total_mmt_booking)) AS totBook';
            } elseif ($bookFrom == 'mmt') {
                $select = 'SUM(total_mmt_booking) AS totBook';
            } elseif ($bookFrom == 'all') {
                $select = 'SUM(total_booked) AS totBook';
            }
        } else {
            $HotelList = array_slice($MasterHotel, 0, 1, true);
        }
        $HotelId = 0;
        $MisData = array();
        foreach ($HotelList as $key => $value) {
            $HotelId = $key;
            $MisData['name'] = $value;
            $HotelRoom = HotelRoom::where(['hotel_id' => $key, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();  // ->pluck('title', 'id')
            $roomData = array();
            if (!empty($HotelRoom)) {
                $roomIds = array_column($HotelRoom, 'id');
                $roomName = array_column($HotelRoom, 'title');
                $roomQty = array_column($HotelRoom, 'quantity');
                $MisData['rooms'] = array_combine($roomName, $roomQty);

                foreach ($HotelRoom as $room) {
                    $BeforeTodayQry = MasterInventory::select('room_id', DB::raw($select))
                                ->where('hotel_id', $key)
                                ->where('room_id', $room['id'])
                                ->where('date', '<', $start_date);
                    if ($vender_id == 3) {
                        $BeforeTodayQry->where('date', '>', $this->ecoStartDate);
                    }
                    $BeforeToday = $BeforeTodayQry->first()->toArray();
                    $MisData['before'][$room['id']] = 0;
                    if (!empty($BeforeToday['totBook'])) {
                        $MisData['before'][$room['id']] = $BeforeToday['totBook'];
                    }

                    $AllBookedQry = MasterInventory::select('room_id', DB::raw($select))
                                ->where('hotel_id', $key)
                                ->where('room_id', $room['id']);
                    if ($vender_id == 3) {
                        $AllBookedQry->where('date', '>', $this->ecoStartDate);
                    }
                    $AllBooked = $AllBookedQry->first()->toArray();

                    $MisData['allBooked'][$room['id']] = 0;
                    if (!empty($AllBooked['totBook'])) {
                        $MisData['allBooked'][$room['id']] = $AllBooked['totBook'];
                    }

                    $AllInitialQry = MasterInventory::select('room_id', DB::raw('SUM(initial_quantity) AS totBook'))
                                ->where('hotel_id', $key)
                                ->where('room_id', $room['id']);
                    if ($vender_id == 3) {
                        $AllInitialQry->where('date', '>', $this->ecoStartDate);
                    }
                    $AllInitial = $AllInitialQry->first()->toArray();

                    $MisData['allInitial'][$room['id']] = 0;
                    if (!empty($AllInitial['totBook'])) {
                        $MisData['allInitial'][$room['id']] = $AllInitial['totBook'];
                    }

                    $MasterInventoryQry = MasterInventory::where('hotel_id', $key)
                                    ->where('room_id', $room['id'])
                                    ->where('date', '>=', $start_date);
                    if ($vender_id == 3) {
                        $MasterInventoryQry->where('date', '>', $this->ecoStartDate);
                    }
                    $MasterInventory = $MasterInventoryQry->orderBy('date', 'ASC')->get();

                    foreach ($MasterInventory as $booked) {
                        $total_booked = 0;
                        if ($bookFrom == 'online') {
                            $total_booked = $booked->total_booked - $booked->total_mmt_booking;
                        } elseif ($bookFrom == 'mmt') {
                            $total_booked = $booked->total_mmt_booking;
                        } elseif ($bookFrom == 'all') {
                            $total_booked = $booked->total_booked;
                        }
                        $roomData[$booked->date][$room['id']] = $total_booked;
                    }
                }
            }
            $MisData['data'] = $roomData;
        }
        // echo "<pre>";print_r($MisData);exit;
        return view('hotels.hotel-book-count-report', compact('MisData', 'MasterHotel', 'HotelId', 'start_date', 'bookFrom'));
    }

    public function hotelAvailablityReport()
    {
        if (!(parent::checkViewPrivilege(92))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();


        $start_date = date("Y-m-d");
        if ($vender_id == 3) { $start_date = $this->ecoInventoryDate; }
        $end_date = date("Y-m-d", strtotime('+ 120 Days'));
        $HotelId = 0;
        if (isset($_GET['hotel_id']) && isset($_GET['check_date'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
            $HotelId = $_GET['hotel_id'];
            $HotelListQry = MasterHotel::where('status', 'publish');
            if ($HotelId != 0) {
                $HotelListQry->where('id', $HotelId);
            }
            $HotelList = $HotelListQry->pluck('name', 'id')->toArray();
        } else {
            $HotelList =  array_slice($MasterHotel, 0, 1, true);
        }
        $MisHotelData = array();
        foreach ($HotelList as $hotelId => $hotel_name) {
            $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->get()->toArray();
            $MisData = $rooms = $roomInitial = array();
            if (!empty($hotelRooms)) {
                $roomName = array_column($hotelRooms, 'title');
                $roomQty = array_column($hotelRooms, 'quantity');
                $rooms = array_combine($roomName, $roomQty);

                foreach ($hotelRooms as $value) {
                    $roomInitial[$value['id']] = 0;
                    $AllInitial = MasterInventory::select('room_id', DB::raw('SUM(total_available) AS totBook'))
                                ->where('hotel_id', $hotelId)
                                ->where('room_id', $value['id'])
                                ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                                ->pluck('totBook', 'room_id')
                                ->toArray();

                    if (!empty($AllInitial) && isset($AllInitial[$value['id']])) {
                        $roomInitial[$value['id']] = $AllInitial[$value['id']];
                    }
                    $MasterInventory = MasterInventory::where('room_id', $value['id'])
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->orderBy('date', 'ASC')
                        ->get();
                    foreach ($MasterInventory as $data) {
                        $BlockedHotels = BlockedHotel::where('hotel_id', $hotelId)
                                        ->where('block_date', date("y-m-d", strtotime($data->date)))
                                        ->WhereRaw("find_in_set('" . $value['id'] . "',rooms)")
                                        ->get()->toArray();
                        if (!empty($BlockedHotels)) {
                            $MisData[$data->date][$value['title']] = array('initial' => $data->initial_quantity, 'available' => 0, 'booked' => $data->total_booked);
                        }
                        else {
                            $MisData[$data->date][$value['title']] = array('initial' => $data->initial_quantity, 'available' => $data->total_available, 'booked' => $data->total_booked);
                        }
                    }
                }
            }
            $MisHotelData[$hotel_name] = array('data' => $MisData, 'rooms' => $rooms, 'total' => $roomInitial);
        }
        // echo "<pre>";print_r($MisHotelData);exit;
        return view('hotels.hotel-availability-report', compact('MasterHotel', 'MisHotelData', 'HotelId', 'start_date', 'end_date'));
    }

    public function hotelroomMisReport(Request $request)
    {
        if (!(parent::checkViewPrivilege(72))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();


        $start_date = date("Y-m-d");
        $end_date = date("Y-m-d", strtotime('+ 120 Days'));
        $HotelId = 0;
        if (isset($_GET['hotel_id']) && isset($_GET['check_date'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
            $HotelId = $_GET['hotel_id'];
            $HotelListQry = MasterHotel::where('status', 'publish');
            if ($HotelId != 0) {
                $HotelListQry->where('id', $HotelId);
            }
            $HotelList = $HotelListQry->pluck('name', 'id')->toArray();
        } else {
            $HotelList =  array_slice($MasterHotel, 0, 1, true);
        }
        $MisHotelData = array();
        foreach ($HotelList as $hotelId => $hotel_name) {
            $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->pluck('title', 'id')->toArray();
            $MisData = array();
            if (!empty($hotelRooms)) {
                foreach ($hotelRooms as $key => $value) {
                    $MasterInventory = MasterInventory::where('room_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->orderBy('date', 'ASC')
                        ->get();
                    foreach ($MasterInventory as $data) {
                        $BlockedHotels = BlockedHotel::where('hotel_id', $hotelId)
                                        ->where('block_date', date("y-m-d", strtotime($data->date)))
                                        ->WhereRaw("find_in_set('" . $key . "',rooms)")
                                        ->get()->toArray();
                        if (!empty($BlockedHotels)) {
                            $MisData[$data->date][$value] = array('initial' => $data->initial_quantity, 'available' => 0, 'booked' => $data->total_booked);
                        }
                        else {
                            $MisData[$data->date][$value] = array('initial' => $data->initial_quantity, 'available' => $data->total_available, 'booked' => $data->total_booked);
                        }
                    }
                }
            }
            $MisHotelData[$hotel_name] = array('data' => $MisData, 'rooms' => array_values($hotelRooms));
        }

        return view('hotels.hotelroom-mis-report', compact('MasterHotel', 'MisHotelData', 'HotelId', 'start_date', 'end_date'));
    }

    public function bookingComarisonReport(Request $request)
    {
        if (!(parent::checkViewPrivilege(72))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();


        $start_date = date("Y-m-d");
        $end_date = date("Y-m-d", strtotime('+ 30 Days'));
        $HotelId = 0;
        if (isset($_GET['hotel_id']) && isset($_GET['check_date'])) {
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
            $HotelId = $_GET['hotel_id'];
            $HotelListQry = MasterHotel::where('status', 'publish');
            if ($HotelId != 0) {
                $HotelListQry->where('id', $HotelId);
            }
            $HotelList = $HotelListQry->pluck('name', 'id')->toArray();
        } else {
            $HotelList =  array_slice($MasterHotel, 0, 1, true);
        }
        $MisHotelData = array();
        foreach ($HotelList as $hotelId => $hotel_name) {
            $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->orderBy('price', 'DESC')->pluck('title', 'id')->toArray();
            $MisData = array();
            if (!empty($hotelRooms)) {
                foreach ($hotelRooms as $key => $value) {
                    $MasterInventory = MasterInventory::where('room_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->orderBy('date', 'ASC')
                        ->get();
                    foreach ($MasterInventory as $data) {

                        $OrderDetail = OrderDetail::select(DB::raw('SUM(service_item_quantity) as totBooked'))
                            ->where('status', 'completed')
                            ->where('service_name_id', $hotelId)
                            ->where('service_item_id', $key)
                            ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                            // ->whereDate('start_date', date("Y-m-d", strtotime($data->date)))
                            ->where('start_date', '<=', $data->date)
                            ->where('end_date', '>', $data->date)
                            ->groupBy('service_item_id')
                            ->first();
                        $OrderDetail = ['totBooked' => $OrderDetail->totBooked ?? 0];

                        $MmtOrders = DB::table('mmt_order_masters')
                            ->join('hotel_rooms', 'mmt_order_masters.RoomTypeCode', '=', 'hotel_rooms.mmt_room_id')
                            ->select(DB::raw('SUM(mmt_order_masters.total_rooms) as totmmtBooked'))
                            ->where('hotel_rooms.id', $key)
                            ->where('mmt_order_masters.service_name_id', $hotelId)
                            // ->whereDate('mmt_order_masters.start_date', date("Y-m-d", strtotime($data->date)))
                            ->where('mmt_order_masters.start_date', '<=', $data->date)
                            ->where('mmt_order_masters.end_date', '>', $data->date)
                            ->where('mmt_order_masters.status', 'confirmed')
                            ->first();
                        $MmtOrders = ['totmmtBooked' => $MmtOrders->totmmtBooked ?? 0];

                        $MisData[$data->date][$value] = array('total_actual_booked' => $OrderDetail['totBooked'] + $MmtOrders['totmmtBooked'], 'total_booked' => $data->total_booked);


                        if (!isset($MisData[$data->date]['Total'])) {
                            $MisData[$data->date]['Total'] = [
                                'total_actual_booked' => 0,
                                'total_booked' => 0
                            ];
                        }

                        $MisData[$data->date]['Total']['total_actual_booked'] += $OrderDetail['totBooked'] + $MmtOrders['totmmtBooked'];
                        $MisData[$data->date]['Total']['total_booked'] += $data->total_booked;

                    }
                }
                foreach ($MisData as $date => $rooms) {
                    if (isset($rooms['Total'])) {
                        $totalData = $rooms['Total'];
                        unset($MisData[$date]['Total']);
                        $MisData[$date]['Total'] = $totalData;
                    }
                }
            }
            $MisHotelData[$hotel_name] = array('data' => $MisData, 'rooms' => array_values($hotelRooms));
        }
        // echo '<pre>';print_r($MisHotelData); exit;

        return view('hotels.booking-comparison-report', compact('MasterHotel', 'MisHotelData', 'HotelId', 'start_date', 'end_date'));
    }

    public function hotelBookingReport(Request $request)
    {
        if (!(parent::checkViewPrivilege(86))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();
        $report_type = 'book_date';
        $MisHotelData = array();
        $check_date = date("Y-m-d");
        $HotelId = 0;
        if (isset($_GET['check_date']) && isset($_GET['report_type']) && isset($_GET['hotel_id'])) {
            $HotelId = $_GET['hotel_id'];

            $HotelList = array();
            if ($HotelId != 0 && isset($MasterHotel[$HotelId])) {
                $HotelList[$HotelId] = $MasterHotel[$HotelId];
            } else {
                $HotelList = $MasterHotel;
            }
            $check_date = date("Y-m-d", strtotime($_GET['check_date']));
            if ($_GET['report_type'] == 'book_date') {
                $report_type = 'book_date';

                $Orders = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                            ->whereIn('service_name_id', array_keys($HotelList))
                            ->where('created_at', 'LIKE', $check_date .'%')
                            ->where('status', '!=', 'partially-cancelled')
                            ->orderBy('created_at', 'DESC')
                            ->get();
                if (!empty($Orders->toArray())) {
                    foreach ($Orders as $key => $value) {
                        $room_details = json_decode($value->room_details, 1);
                        $rooms = '';
                        foreach ($room_details as $room) {
                            $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                        }
                        $rooms = rtrim($rooms, ',');
                        $difference = strtotime($value->end_date) - strtotime($value->start_date);
                        $days = round($difference / (60 * 60 * 24));
                        $night = ($days == 0) ? 1 : $days;
                        $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                        $MisHotelData[] = array(
                            'link' => 1,
                            'invoice_id' => $value->invoice_id,
                            'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                            'oderID' => $value->id,
                            'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                            'guest_name' => $value->customer_name,
                            'guest_phone' => $value->customer_phone,
                            'guest_email' => $value->customer_email,
                            'unit_name' => $value->service_name,
                            'rooms' => $rooms,
                            'check_in' => date("d-M-Y", strtotime($value->start_date)),
                            'check_out' => date("d-M-Y", strtotime($value->end_date)),
                            'nights' => $night,
                            'total_amount' => $value->total_order_price,
                            'order_type' => $value->order_type,
                            'status' => $status,
                            'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                            'book_from' => 'website'
                        );
                    }
                }
                $MmtOrders = DB::table('mmt_order_masters')
                            ->whereIn('service_name_id', array_keys($HotelList))
                            ->where('booking_date', 'LIKE', $check_date .'%')
                            ->get();
                if (!empty($MmtOrders->toArray())) {
                    foreach ($MmtOrders as $key => $value) {
                        //
                        // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                        $rooms = '';
                        if ($value->booking_vendor_name == 'ClearTrip') {
                            $room_details = json_decode($value->room_details, 1);
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                        } else {
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                        }
                        $difference = strtotime($value->end_date) - strtotime($value->start_date);
                        $days = round($difference / (60 * 60 * 24));
                        $night = ($days == 0) ? 1 : $days;
                        $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';
                        $link = 0;
                        if (!empty($value->invoice)) {
                            $link = 1;
                        }

                        $MisHotelData[] = array(
                            'link' => $link,
                            'invoice_id' => $value->order_id,
                            'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                            'oderID' => $value->id,
                            'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                            'guest_name' => $value->customer_name,
                            'guest_phone' => $value->customer_phone,
                            'guest_email' => $value->customer_email,
                            'unit_name' => $value->service_name,
                            'rooms' => $rooms,
                            'check_in' => date("d-M-Y", strtotime($value->start_date)),
                            'check_out' => date("d-M-Y", strtotime($value->end_date)),
                            'nights' => $night,
                            'total_amount' => $value->total_order_price,
                            'order_type' => $value->booking_vendor_name,
                            'status' => $status,
                            'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                            'book_from' => 'ota'
                        );
                    }
                }
            } elseif ($_GET['report_type'] == 'stay_date') {
                $report_type = 'stay_date';
                // $Orders = OrderMaster::where(['status' => 'completed'])
                //         ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
                //         ->whereIn('service_name_id', array_keys($HotelList))
                //         ->where('start_date', '<=', $check_date)
                //         ->where('end_date', '>', $check_date)
                //         ->get();

                $Orders = DB::table("order_masters AS OM")
                        ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                        ->where(['OM.status' => 'completed'])
                        ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                        ->whereIn('OD.service_name_id', array_keys($HotelList))
                        ->where('OD.start_date', '<=', $check_date)
                        ->where('OD.end_date', '>', $check_date)
                        ->select('OM.*')
                        ->groupBy('OM.id')
                        ->get();
                if (!empty($Orders->toArray())) {
                    foreach ($Orders as $key => $value) {
                        $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                        if ($value->service_type == 'hotel') {
                            $room_request = json_decode($value->room_request, 1);
                            foreach ($room_request as $roomno) {
                                $HotelRoom = HotelRoom::find($roomno['id']);
                                if ($roomno['child'] > 0) {
                                    if ($roomno['child'] < $HotelRoom->children) {
                                        $total_occ += $roomno['adult'];
                                    } else {
                                        $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                    }
                                } else {
                                    $total_occ += $roomno['adult'];
                                }
                            }
                            $room_details = json_decode($value->room_details, 1);
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                            $difference = strtotime($value->end_date) - strtotime($value->start_date);
                            $days = round($difference / (60 * 60 * 24));
                            $night = ($days == 0) ? 1 : $days;
                            $start_date = date("d-M-Y", strtotime($value->start_date));
                            $end_date = date("d-M-Y", strtotime($value->end_date));
                            $hotelId = $value->service_name_id;
                            $hotelName = $value->service_name;
                        } else {
                            $OrderDetail = OrderDetail::select('service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                            if (empty($OrderDetail)) {
                                continue;
                            }
                            $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                            $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                            $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                            $night = 1;
                            $hotelId = $OrderDetail->service_name_id;
                            $hotelName = $OrderDetail->service_name;
                            $value->total_rooms = $OrderDetail->totBooked;
                            $total_occ = $value->total_guests;
                        }

                        $MisHotelData[$hotelId]['data'][] = array(
                            'link' => 1,
                            'invoice_id' => $value->invoice_id,
                            'oderID' => $value->id,
                            'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                            'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                            'guest_name' => $value->customer_name,
                            'guest_phone' => $value->customer_phone,
                            'guest_email' => $value->customer_email,
                            'sr_citizen' => $value->senior_citizen,
                            'pickup' => $value->need_pickup,
                            'unit_name' => $hotelName,
                            'rooms' => $rooms,
                            'check_in' => $start_date,
                            'check_out' => $end_date,
                            'nights' => $night,
                            'occupancy' => $total_occ,
                            'sub_total' => $value->sub_total_price,
                            'gst' => $value->tax_amount,
                            'total_amount' => $value->total_order_price,
                            'order_type' => $value->order_type,
                            'service_type' => $value->service_type,
                            'book_from' => 'website'
                        );
                        $MisHotelData[$hotelId]['name'] = $hotelName;
                        $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                        $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                        $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                    }
                    foreach ($MisHotelData as $id => $val) {
                        $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                        ->where(['status' => 'completed', 'service_name_id' => $id])
                                        ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                        ->where('start_date', '<=', $check_date)
                                        ->where('end_date', '>', $check_date)
                                        ->groupBy('service_item_id')
                                        ->pluck('totBooked', 'service_item_name')->toArray();
                        $MisHotelData[$id]['rooms'] = $OrderDetail;
                    }
                }
                $MmtOrders = DB::table('mmt_order_masters')
                            ->whereIn('service_name_id', array_keys($HotelList))
                            ->where('start_date', '<=', $check_date)
                            ->where('end_date', '>', $check_date)
                            ->where('status', 'confirmed')
                            ->get();
                if (!empty($MmtOrders->toArray())) {
                    foreach ($MmtOrders as $key => $value) {
                        // $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                        $rooms = '';
                        if ($value->booking_vendor_name == 'ClearTrip') {
                            $room_details = json_decode($value->room_details, 1);
                            foreach ($room_details as $room) {
                                $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                            }
                            $rooms = rtrim($rooms, ',');
                        } else {
                            $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                        }
                        $total_occ = 0;
                        $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                        $room_response = json_decode($value->response, 1);
                        $room_request = $room_response['Booking']['RoomStay']['Room'];
                        if ($value->booking_vendor_name == 'ClearTrip') {
                            $total_occ = $value->extra_guests;
                        } else {
                            if ($value->total_rooms > 1) {
                                foreach ($room_request as $roomno) {
                                    if ($roomno['Child'] > 0) {
                                        $add_child = 0;
                                        if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                            $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                            if (!empty($filter_res)) { $add_child = count($filter_res); }
                                        } elseif (isset($roomno['Age'])) {
                                            $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                        }
                                        if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                            $total_occ += $roomno['Adult'] + $add_child;
                                        } else {
                                            $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                        }
                                    } else {
                                        $total_occ += $roomno['Adult'];
                                    }
                                }
                            } else {
                                if ($value->total_child > 0) {
                                    $add_child = 0;
                                    if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                        $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                        if (!empty($filter_res)) { $add_child = count($filter_res); }
                                    } elseif (isset($room_request['Age'])) {
                                        $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                                    }
                                    $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                                } else {
                                    $total_occ = $value->total_adults;
                                }
                            }
                        }
                        $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;

                        $difference = strtotime($value->end_date) - strtotime($value->start_date);
                        $days = round($difference / (60 * 60 * 24));
                        $night = ($days == 0) ? 1 : $days;
                        $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';
                        $link = 0;
                        if (!empty($value->invoice)) {
                            $link = 1;
                        }

                        $MisHotelData[$value->service_name_id]['data'][] = array(
                            'link' => $link,
                            'invoice_id' => $value->order_id,
                            'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                            'oderID' => $value->id,
                            'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                            'guest_name' => $value->customer_name,
                            'guest_phone' => $value->customer_phone,
                            'guest_email' => $value->customer_email,
                            'sr_citizen' => 0,
                            'pickup' => 'No',
                            'unit_name' => $value->service_name,
                            'rooms' => $rooms,
                            'check_in' => date("d-M-Y", strtotime($value->start_date)),
                            'check_out' => date("d-M-Y", strtotime($value->end_date)),
                            'nights' => $night,
                            'occupancy' => $total_occ,
                            'sub_total' => $value->sub_total_price,
                            'gst' => $value->tax_amount,
                            'total_amount' => $value->total_order_price,
                            'order_type' => $value->booking_vendor_name,
                            'service_type' => '',
                            'book_from' => 'ota'
                        );
                        $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                        $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                        $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                        $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                    }
                }
            }
        } else {
            $Orders = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                            ->whereIn('service_name_id', array_keys($MasterHotel))
                            ->where('created_at', 'LIKE', $check_date .'%')
                            ->where('status', '!=', 'partially-cancelled')
                            ->orderBy('created_at', 'DESC')
                            ->get();
            if (!empty($Orders->toArray())) {
                foreach ($Orders as $key => $value) {
                    $room_details = json_decode($value->room_details, 1);
                    $rooms = '';
                    foreach ($room_details as $room) {
                        $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                    }
                    $rooms = rtrim($rooms, ',');
                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $night = ($days == 0) ? 1 : $days;
                    $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                    $MisHotelData[] = array(
                        'link' => 1,
                        'invoice_id' => $value->invoice_id,
                        'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                        'oderID' => $value->id,
                        'invoice' => $value->invoice,
                        'confirm_voucher' => $value->confimation_voucher,
                        'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                        'guest_name' => $value->customer_name,
                        'guest_phone' => $value->customer_phone,
                        'guest_email' => $value->customer_email,
                        'unit_name' => $value->service_name,
                        'rooms' => $rooms,
                        'check_in' => date("d-M-Y", strtotime($value->start_date)),
                        'check_out' => date("d-M-Y", strtotime($value->end_date)),
                        'nights' => $night,
                        'total_amount' => $value->total_order_price,
                        'order_type' => $value->order_type,
                        'status' => $status,
                        'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                        'book_from' => 'website'
                    );
                }
            }
            $MmtOrders = DB::table('mmt_order_masters')
                            ->whereIn('service_name_id', array_keys($MasterHotel))
                            ->where('booking_date', 'LIKE', $check_date .'%')
                            ->get();
            if (!empty($MmtOrders->toArray())) {
                foreach ($MmtOrders as $key => $value) {
                    $rooms = '';
                    if ($value->booking_vendor_name == 'ClearTrip') {
                        $room_details = json_decode($value->room_details, 1);
                        foreach ($room_details as $room) {
                            $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                        }
                        $rooms = rtrim($rooms, ',');
                    } else {
                        $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                    }
                    // $room_details = json_decode($value->room_details, 1);
                    // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                    // $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                    // $rooms = '';
                    // foreach ($room_details as $room) {
                    //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                    // }
                    // $rooms = rtrim($rooms, ',');
                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $night = ($days == 0) ? 1 : $days;
                    $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';
                    $link = 0;
                    if (!empty($value->invoice)) {
                        $link = 1;
                    }

                    $MisHotelData[] = array(
                        'link' => $link,
                        'invoice_id' => $value->order_id,
                        'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                        'oderID' => $value->id,
                        'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                        'guest_name' => $value->customer_name,
                        'guest_phone' => $value->customer_phone,
                        'guest_email' => $value->customer_email,
                        'unit_name' => $value->service_name,
                        'rooms' => $rooms,
                        'check_in' => date("d-M-Y", strtotime($value->start_date)),
                        'check_out' => date("d-M-Y", strtotime($value->end_date)),
                        'nights' => $night,
                        'total_amount' => $value->total_order_price,
                        'order_type' => $value->booking_vendor_name,
                        'status' => $status,
                        'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                        'book_from' => 'ota'
                    );
                }
            }
        }
        // echo "<pre>";print_r($MisHotelData);exit;
        return view('hotels.hotel-booking-report', compact('MisHotelData', 'check_date', 'report_type', 'MasterHotel', 'HotelId'));
    }

    public function hotelRoomstayReport(Request $request)
    {
        if (!(parent::checkViewPrivilege(98))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $MasterHotelQuery = DB::table("master_hotels"); //MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();
        $HotelList = array(); // $MasterHotel;
        $report_type = 'stay_date';
        $MisHotelData = array();
        $check_date = date("Y-m-d");
        $HotelId = 0;
        if (isset($_GET['check_date']) && isset($_GET['hotel_id']) && isset($_GET['report_type'])) {
            $report_type = $_GET['report_type'];
            $HotelId = $_GET['hotel_id'];
            $check_date = date("Y-m-d", strtotime($_GET['check_date']));
            if ($HotelId != 0 && isset($MasterHotel[$HotelId])) {
                $HotelList[$HotelId] = $MasterHotel[$HotelId];
            } else {
                $HotelList = $MasterHotel;
            }
        } else {
            $HotelList = $MasterHotel;
        }
        if ($report_type == 'stay_date') {
            // $Orders = OrderMaster::where(['status' => 'completed'])
            //         ->whereRaw("(service_type = 'hotel' OR service_category = 'package')")
            //         ->whereIn('service_name_id', array_keys($HotelList))
            //         ->where('start_date', '<=', $check_date)
            //         ->where('end_date', '>', $check_date)
            //         ->get();
            $Orders = DB::table("order_masters AS OM")
                    ->join('order_details AS OD', 'OM.id', '=', 'OD.order_master_id')
                    ->where(['OM.status' => 'completed'])
                    ->whereRaw("(OM.service_type = 'hotel' OR OM.service_category = 'package')")
                    ->whereIn('OD.service_name_id', array_keys($HotelList))
                    ->where('OD.start_date', '<=', $check_date)
                    ->where('OD.end_date', '>', $check_date)
                    ->select('OM.*')
                    ->groupBy('OM.id')
                    ->get();
            if (!empty($Orders->toArray())) {
                foreach ($Orders as $key => $value) {
                    $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                    if ($value->service_type == 'hotel') {
                        $room_request = json_decode($value->room_request, 1);
                        foreach ($room_request as $roomno) {
                            $HotelRoom = HotelRoom::find($roomno['id']);
                            if ($roomno['child'] > 0) {
                                if ($roomno['child'] < $HotelRoom->children) {
                                    $total_occ += $roomno['adult'];
                                } else {
                                    $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                                }
                            } else {
                                $total_occ += $roomno['adult'];
                            }
                        }
                        $room_details = json_decode($value->room_details, 1);
                        foreach ($room_details as $room) {
                            $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                        }
                        $rooms = rtrim($rooms, ',');
                        $difference = strtotime($value->end_date) - strtotime($value->start_date);
                        $days = round($difference / (60 * 60 * 24));
                        $night = ($days == 0) ? 1 : $days;
                        $start_date = date("d-M-Y", strtotime($value->start_date));
                        $end_date = date("d-M-Y", strtotime($value->end_date));
                        $hotelId = $value->service_name_id;
                        $hotelName = $value->service_name;
                    } else {
                        $OrderDetail = OrderDetail::select('service_item_name', 'start_date', 'end_date', 'service_name_id', 'service_name', DB::raw('sum(service_item_quantity) as totBooked'))->where(['order_master_id' => $value->id, 'start_date' => $check_date])->groupBy('service_item_id')->first();
                        if (empty($OrderDetail)) {
                            continue;
                        }
                        $rooms = $OrderDetail->totBooked .' '. $OrderDetail->service_item_name;
                        $start_date = date("d-M-Y", strtotime($OrderDetail->start_date));
                        $end_date = date("d-M-Y", strtotime($OrderDetail->end_date));
                        $night = 1;
                        $hotelId = $OrderDetail->service_name_id;
                        $hotelName = $OrderDetail->service_name;
                        $value->total_rooms = $OrderDetail->totBooked;
                        $total_occ = $value->total_guests;
                    }
                    $total_adult = $total_occ;
                    $total_child = $value->total_guests - $total_adult;

                    $MisHotelData[$hotelId]['data'][] = array(
                        'link' => 1,
                        'invoice_id' => $value->invoice_id,
                        'oderID' => $value->id,
                        'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                        'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                        'guest_name' => $value->customer_name,
                        'guest_phone' => $value->customer_phone,
                        'guest_email' => $value->customer_email,
                        'sr_citizen' => $value->senior_citizen,
                        'pickup' => $value->need_pickup,
                        'unit_name' => $hotelName,
                        'rooms' => $rooms,
                        'check_in' => $start_date,
                        'check_out' => $end_date,
                        'nights' => $night,
                        'occupancy' => $total_occ,
                        'total_adult' => $total_adult,
                        'total_child' => $total_child,
                        // 'sub_total' => $value->sub_total_price,
                        // 'gst' => $value->tax_amount,
                        // 'total_amount' => $value->total_order_price,
                        'order_type' => $value->order_type,
                        'service_type' => $value->service_type
                    );
                    $MisHotelData[$hotelId]['name'] = $hotelName;
                    $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                    $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                    $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + $total_adult : $total_adult;
                    $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + $total_child : $total_child;
                    $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                }
                foreach ($MisHotelData as $id => $val) {
                    $OrderDetail = OrderDetail::select('service_item_name', DB::raw('sum(service_item_quantity) as totBooked'))
                                    ->where(['status' => 'completed', 'service_name_id' => $id])
                                    ->whereRaw("(service_type = 'hotel' OR service_type = 'package')")
                                    ->where('start_date', '<=', $check_date)
                                    ->where('end_date', '>', $check_date)
                                    ->groupBy('service_item_id')
                                    ->pluck('totBooked', 'service_item_name')->toArray();
                    $MisHotelData[$id]['rooms'] = $OrderDetail;
                }
            }
            $MmtOrders = DB::table('mmt_order_masters')
                        ->whereIn('service_name_id', array_keys($HotelList))
                        ->where('start_date', '<=', $check_date)
                        ->where('end_date', '>', $check_date)
                        ->where('status', 'confirmed')
                        ->get();
            if (!empty($MmtOrders->toArray())) {
                foreach ($MmtOrders as $key => $value) {
                    $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                    $total_occ = 0;
                    $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                    $room_response = json_decode($value->response, 1);
                    $room_request = $room_response['Booking']['RoomStay']['Room'];
                    if ($value->total_rooms > 1) {
                        foreach ($room_request as $roomno) {
                            if ($roomno['Child'] > 0) {
                                $add_child = 0;
                                if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                                    $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                                    if (!empty($filter_res)) { $add_child = count($filter_res); }
                                } elseif (isset($roomno['Age'])) {
                                    $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                                }
                                if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                                    $total_occ += $roomno['Adult'] + $add_child;
                                } else {
                                    $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                                }
                            } else {
                                $total_occ += $roomno['Adult'];
                            }
                        }
                    } else {
                        if ($value->total_child > 0) {
                            $add_child = 0;
                            if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                                $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                                if (!empty($filter_res)) { $add_child = count($filter_res); }
                            } elseif (isset($room_request['Age'])) {
                                $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                            }
                            $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                        } else {
                            $total_occ = $value->total_adults;
                        }
                    }
                    $total_child = $value->total_guests - $total_occ;

                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $night = ($days == 0) ? 1 : $days;
                    $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';

                    $MisHotelData[$value->service_name_id]['data'][] = array(
                        'link' => 0,
                        'invoice_id' => $value->order_id,
                        'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                        'oderID' => $value->id,
                        'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                        'guest_name' => $value->customer_name,
                        'guest_phone' => $value->customer_phone,
                        'guest_email' => $value->customer_email,
                        'sr_citizen' => 0,
                        'pickup' => 'No',
                        'unit_name' => $value->service_name,
                        'rooms' => $rooms,
                        'check_in' => date("d-M-Y", strtotime($value->start_date)),
                        'check_out' => date("d-M-Y", strtotime($value->end_date)),
                        'nights' => $night,
                        'occupancy' => $total_occ,
                        'total_adult' => $total_occ,
                        'total_child' => $total_child,
                        // 'sub_total' => $value->sub_total_price,
                        // 'gst' => $value->tax_amount,
                        // 'total_amount' => $value->total_order_price,
                        'order_type' => $value->booking_vendor_name,
                        'service_type' => ''
                    );
                    $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
                    $MisHotelData[$value->service_name_id]['total_book'] = (isset($MisHotelData[$value->service_name_id]['total_book'])) ? $MisHotelData[$value->service_name_id]['total_book'] + 1 : 1;
                    $MisHotelData[$value->service_name_id]['total_occupancy'] = (isset($MisHotelData[$value->service_name_id]['total_occupancy'])) ? $MisHotelData[$value->service_name_id]['total_occupancy'] + $total_occ : $total_occ;
                    $MisHotelData[$value->service_name_id]['total_rooms'] = (isset($MisHotelData[$value->service_name_id]['total_rooms'])) ? $MisHotelData[$value->service_name_id]['total_rooms'] + $value->total_rooms : $value->total_rooms;
                    $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] = (isset($MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName])) ? $MisHotelData[$value->service_name_id]['rooms'][$value->RoomTypeName] + $value->total_rooms : $value->total_rooms;
                    $MisHotelData[$value->service_name_id]['total_adult'] = (isset($MisHotelData[$value->service_name_id]['total_adult'])) ? $MisHotelData[$value->service_name_id]['total_adult'] + $total_occ : $total_occ;
                    $MisHotelData[$value->service_name_id]['total_child'] = (isset($MisHotelData[$value->service_name_id]['total_child'])) ? $MisHotelData[$value->service_name_id]['total_child'] + $total_child : $total_child;
                }
            }
            $BlockList = HotelAvailability::whereIn('hotel_id', array_keys($HotelList))
                        ->where(['block_date' => $check_date, 'status' => 1])
                        ->get();
            if (!empty($BlockList->toArray())) {
                foreach ($BlockList as $key => $value) {
                    $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                    $hotelId = $value->hotel_id;
                    $hotelName = $value->hotel_name;
                    $rooms = $value->quantity .' '. $value->room_name;
                    $start_date = date("d-m-Y", strtotime($value->block_date));
                    $end_date = date("d-m-Y", strtotime($start_date .'+ 1 Days'));

                    $MisHotelData[$hotelId]['data'][] = array(
                        'link' => 0,
                        'invoice_id' => 'N/A',
                        'oderID' => '',
                        'invoice_slno' => 'N/A',
                        'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                        'guest_name' => $value->block_reason,
                        'guest_phone' => '',
                        'guest_email' => '',
                        'sr_citizen' => 0,
                        'pickup' => 'No',
                        'unit_name' => $hotelName,
                        'rooms' => $rooms,
                        'check_in' => $start_date,
                        'check_out' => $end_date,
                        'nights' => 1,
                        'total_adult' => 0,
                        'total_child' => 0,
                        'order_type' => "Blocked",
                        'service_type' => ''
                    );
                    $MisHotelData[$hotelId]['name'] = $hotelName;
                    $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                    $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                    $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->quantity : $value->quantity;
                    $MisHotelData[$hotelId]['rooms'][$value->room_name] = (isset($MisHotelData[$hotelId]['rooms'][$value->room_name])) ? $MisHotelData[$hotelId]['rooms'][$value->room_name] + $value->quantity : $value->quantity;
                    $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + 0 : 0;
                    $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + 0 : 0;
                }
            }
            $FullBlockList = BlockedHotel::whereIn('hotel_id', array_keys($HotelList))
                        ->where(['block_date' => $check_date])
                        ->get();
            if (!empty($FullBlockList->toArray())) {
                foreach ($FullBlockList as $key => $value) {
                    $hotelId = $hotelName = $rooms = $start_date = $end_date = '';$night = $total_occ = 0;
                    $hotelId = $value->hotel_id;
                    $hotelName = $value->hotel_name;
                    $rooms = '';
                    $MasterInventory = DB::table("master_inventory as MI")
                                    ->join("hotel_rooms as HR", "MI.room_id", "=", "HR.id")
                                    ->whereIn("MI.room_id", explode(',', $value->rooms))
                                    ->where("MI.date", $value->block_date)
                                    ->pluck('MI.total_available', 'HR.title')->toArray();
                    if (!empty($MasterInventory)) {
                        foreach ($MasterInventory as $r_name => $rQty) {
                            $rooms .= $rQty .' '. $r_name .',';
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $rQty : $rQty;
                            $MisHotelData[$hotelId]['rooms'][$r_name] = (isset($MisHotelData[$hotelId]['rooms'][$r_name])) ? $MisHotelData[$hotelId]['rooms'][$r_name] + $rQty : $rQty;
                        }
                        // $rooms .= implode(', ', array_map(function ($v, $k) { return $k .' '. $v; },$MasterInventory));
                    } else {
                        $HotelRooms = HotelRoom::whereIn('id', explode(',', $value->rooms))->pluck('quantity', 'title')->toArray();
                        foreach ($HotelRooms as $r_name => $rQty) {
                            $rooms .= $rQty .' '. $r_name;
                            $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $rQty : $rQty;
                            $MisHotelData[$hotelId]['rooms'][$r_name] = (isset($MisHotelData[$hotelId]['rooms'][$r_name])) ? $MisHotelData[$hotelId]['rooms'][$r_name] + $rQty : $rQty;
                        }
                    }
                    $rooms = rtrim($rooms, ',');
                    $start_date = date("d-m-Y", strtotime($value->block_date));
                    $end_date = date("d-m-Y", strtotime($start_date .'+ 1 Days'));

                    $MisHotelData[$hotelId]['data'][] = array(
                        'link' => 0,
                        'invoice_id' => 'N/A',
                        'oderID' => '',
                        'invoice_slno' => 'N/A',
                        'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                        'guest_name' => $value->block_reason,
                        'guest_phone' => '',
                        'guest_email' => '',
                        'sr_citizen' => 0,
                        'pickup' => 'No',
                        'unit_name' => $hotelName,
                        'rooms' => $rooms,
                        'check_in' => $start_date,
                        'check_out' => $end_date,
                        'nights' => 1,
                        'total_adult' => 0,
                        'total_child' => 0,
                        'order_type' => "Blocked",
                        'service_type' => ''
                    );
                    $MisHotelData[$hotelId]['name'] = $hotelName;
                    $MisHotelData[$hotelId]['total_book'] = (isset($MisHotelData[$hotelId]['total_book'])) ? $MisHotelData[$hotelId]['total_book'] + 1 : 1;
                    $MisHotelData[$hotelId]['total_occupancy'] = (isset($MisHotelData[$hotelId]['total_occupancy'])) ? $MisHotelData[$hotelId]['total_occupancy'] + $total_occ : $total_occ;
                    // $MisHotelData[$hotelId]['total_rooms'] = (isset($MisHotelData[$hotelId]['total_rooms'])) ? $MisHotelData[$hotelId]['total_rooms'] + $value->quantity : $value->quantity;
                    // $MisHotelData[$hotelId]['rooms'][$value->room_name] = (isset($MisHotelData[$hotelId]['rooms'][$value->room_name])) ? $MisHotelData[$hotelId]['rooms'][$value->room_name] + $value->quantity : $value->quantity;
                    $MisHotelData[$hotelId]['total_adult'] = (isset($MisHotelData[$hotelId]['total_adult'])) ? $MisHotelData[$hotelId]['total_adult'] + 0 : 0;
                    $MisHotelData[$hotelId]['total_child'] = (isset($MisHotelData[$hotelId]['total_child'])) ? $MisHotelData[$hotelId]['total_child'] + 0 : 0;
                }
            }
        } else {
            $Orders = OrderMaster::where(['service_type' => 'hotel', 'payment_status' => 'success'])
                        ->whereIn('service_name_id', array_keys($HotelList))
                        ->where('created_at', 'LIKE', $check_date .'%')
                        ->where('status', 'completed')
                        ->orderBy('created_at', 'DESC')
                        ->get();
            if (!empty($Orders->toArray())) {
                foreach ($Orders as $key => $value) {
                    $room_details = json_decode($value->room_details, 1);
                    $rooms = '';$total_occ = 0;
                    foreach ($room_details as $room) {
                        $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                    }
                    $rooms = rtrim($rooms, ',');
                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $night = ($days == 0) ? 1 : $days;
                    $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';
                    $room_request = json_decode($value->room_request, 1);
                    foreach ($room_request as $roomno) {
                        $HotelRoom = HotelRoom::find($roomno['id']);
                        if ($roomno['child'] > 0) {
                            if ($roomno['child'] < $HotelRoom->children) {
                                $total_occ += $roomno['adult'];
                            } else {
                                $total_occ += ($roomno['adult'] + $roomno['child']) - $HotelRoom->children;
                            }
                        } else {
                            $total_occ += $roomno['adult'];
                        }
                    }
                    $total_adult = $total_occ;
                    $total_child = $value->total_guests - $total_adult;

                    $MisHotelData[] = array(
                        'link' => 1,
                        'invoice_id' => $value->invoice_id,
                        'invoice_slno' => !empty($value->invoice_serial) ? $value->invoice_serial : 'N/A',
                        'oderID' => $value->id,
                        'book_date' => date("d-M-Y h:i a", strtotime($value->created_at)),
                        'guest_name' => $value->customer_name,
                        'guest_phone' => $value->customer_phone,
                        'guest_email' => $value->customer_email,
                        'unit_name' => $value->service_name,
                        'rooms' => $rooms,
                        'check_in' => date("d-M-Y", strtotime($value->start_date)),
                        'check_out' => date("d-M-Y", strtotime($value->end_date)),
                        'nights' => $night,
                        'total_amount' => $value->total_order_price,
                        'order_type' => $value->order_type,
                        'status' => $status,
                        'occupancy' => $total_occ,
                        'total_adult' => $total_adult,
                        'total_child' => $total_child,
                        // 'cancel_date' => date("d-M-Y", strtotime($value->cancel_date))
                    );
                }
            }
            $MmtOrders = DB::table('mmt_order_masters')
                        ->whereIn('service_name_id', array_keys($HotelList))
                        ->where('booking_date', 'LIKE', $check_date .'%')
                        ->where('status', 'confirmed')
                        ->get();
            if (!empty($MmtOrders->toArray())) {
                foreach ($MmtOrders as $key => $value) {
                    // $room_details = json_decode($value->room_details, 1);
                    // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                    // $rooms = $value->total_rooms .' '. $value->RoomTypeName;

                    // $rooms = '';
                    // foreach ($room_details as $room) {
                    //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                    // }
                    // $rooms = rtrim($rooms, ',');
                    // $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    // $days = round($difference / (60 * 60 * 24));
                    // $night = ($days == 0) ? 1 : $days;
                    // $status = ($value->status == 'cancelled') ? 'Cancelled' : 'Confirmed';
                    // $HotelRoom = HotelRoom::where('mmt_room_id', $value->RoomTypeCode)->first();
                    // $room_response = json_decode($value->response, 1);
                    // $room_request = $room_response['Booking']['RoomStay']['Room'];
                    // $total_occ = 0;
                    // if ($value->total_rooms > 1) {
                    //     foreach ($room_request as $roomno) {
                    //         if ($roomno['Child'] > 0) {
                    //             $add_child = 0;
                    //             if (isset($roomno['Age']) && is_array($roomno['Age'])) {
                    //                 $filter_res = array_filter($roomno['Age'], function($n) { return $n > 6; });
                    //                 if (!empty($filter_res)) { $add_child = count($filter_res); }
                    //             } elseif (isset($roomno['Age'])) {
                    //                 $add_child = ($roomno['Age'] > 6) ? $roomno['Child'] : 0;
                    //             }
                    //             if ($roomno['Child'] < $HotelRoom->children || $HotelRoom->children == 0) {
                    //                 $total_occ += $roomno['Adult'] + $add_child;
                    //             } else {
                    //                 $total_occ += ($roomno['Adult'] + $roomno['Child'] + $add_child) - $HotelRoom->children;
                    //             }
                    //         } else {
                    //             $total_occ += $roomno['Adult'];
                    //         }
                    //     }
                    // } else {
                    //     if ($value->total_child > 0) {
                    //         $add_child = 0;
                    //         if (isset($room_request['Age']) && is_array($room_request['Age'])) {
                    //             $filter_res = array_filter($room_request['Age'], function($n) { return $n > 6; });
                    //             if (!empty($filter_res)) { $add_child = count($filter_res); }
                    //         } elseif (isset($room_request['Age'])) {
                    //             $add_child = ($room_request['Age'] > 6) ? $room_request['Child'] : 0;
                    //         }
                    //         $total_occ = ($value->total_adults + $value->total_child + $add_child) - $HotelRoom->children;
                    //     } else {
                    //         $total_occ = $value->total_adults;
                    //     }
                    // }
                    // $total_child = $value->total_guests - $total_occ;

                    // $room_details = json_decode($value->room_details, 1);
                    // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                    $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                    // $rooms = '';
                    // foreach ($room_details as $room) {
                    //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                    // }
                    // $rooms = rtrim($rooms, ',');
                    $difference = strtotime($value->end_date) - strtotime($value->start_date);
                    $days = round($difference / (60 * 60 * 24));
                    $night = ($days == 0) ? 1 : $days;
                    $status = ($value->status == 'cancelled') ? 'Cancelled , ('. date("d-M-Y", strtotime($value->cancel_date)) .')' : 'Confirmed';

                    $MisHotelData[] = array(
                        'link' => 0,
                        'invoice_id' => $value->order_id,
                        'invoice_slno' => !empty($value->invoice_id) ? $value->invoice_id : 'N/A',
                        'oderID' => $value->id,
                        'book_date' => date("d-M-Y h:i a", strtotime($value->booking_date)),
                        'guest_name' => $value->customer_name,
                        'guest_phone' => $value->customer_phone,
                        'guest_email' => $value->customer_email,
                        'unit_name' => $value->service_name,
                        'rooms' => $rooms,
                        'check_in' => date("d-M-Y", strtotime($value->start_date)),
                        'check_out' => date("d-M-Y", strtotime($value->end_date)),
                        'nights' => $night,
                        'total_amount' => $value->total_order_price,
                        'order_type' => $value->booking_vendor_name,
                        'status' => $status,
                        'occupancy' => 0,
                        'total_adult' => 0,
                        'total_child' => 0,
                    );
                }
            }
        }
        // echo "<pre>";print_r($MisHotelData);exit;
        return view('hotels.hotel-roomstay-report', compact('MisHotelData', 'check_date', 'report_type', 'MasterHotel', 'HotelId'));
    }

    public function hotelCancelReport(Request $request)
    {
        if (!(parent::checkViewPrivilege(87))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = 0;
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('name', 'id')->toArray();
        $start_date = date("Y-m-d", strtotime('-30 Days'));
        if ($vender_id == 3) {
            $start_date = $this->ecoStartDate;
        }
        $end_date = date("Y-m-d");
        $MisHotelData = array();
        $HotelId = 0;
        $HotelList = array();
        if (isset($_GET['check_date']) && isset($_GET['hotel_id'])) {
            $HotelId = $_GET['hotel_id'];
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));

            if ($HotelId != 0 && isset($MasterHotel[$HotelId])) {
                $HotelList[$HotelId] = $MasterHotel[$HotelId];
            } else {
                $HotelList = $MasterHotel;
            }
        } else {
            $HotelList = $MasterHotel;
        }
        $Orders = OrderMaster::where(['service_type' => 'hotel', 'status' => 'cancelled', 'payment_status' => 'success'])
                    ->whereIn('service_name_id', array_keys($HotelList))
                    ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                    ->orderBy('cancel_date', 'DESC')
                    ->get();
        if (!empty($Orders->toArray())) {
            foreach ($Orders as $key => $value) {
                $room_details = json_decode($value->room_details, 1);
                $rooms = '';
                foreach ($room_details as $room) {
                    $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                }
                $rooms = rtrim($rooms, ',');
                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                $days = round($difference / (60 * 60 * 24));
                $night = ($days == 0) ? 1 : $days;

                $MisHotelData[$value->service_name_id]['data'][] = array(
                    'invoice_id' => $value->invoice_id,
                    'oderID' => $value->id,
                    'book_date' => date("d-M-Y", strtotime($value->created_at)),
                    'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                    'cancel_time' => date("h:i a", strtotime($value->cancel_date)),
                    'guest_name' => $value->customer_name,
                    'guest_phone' => $value->customer_phone,
                    'guest_email' => $value->customer_email,
                    'unit_name' => $value->service_name,
                    'rooms' => $rooms,
                    'check_in' => date("d-M-Y", strtotime($value->start_date)),
                    'check_out' => date("d-M-Y", strtotime($value->end_date)),
                    'nights' => $night,
                    'total_amount' => $value->total_order_price,
                    'refund_amount' => $value->refund_amount,
                    'order_type' => $value->order_type,
                    'cancel_voucher' => $value->cancel_voucher,
                    'platform' => 'website'
                );
                $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
            }
        }
        $MmtOrders = DB::table('mmt_order_masters')
                    ->whereIn('service_name_id', array_keys($HotelList))
                    ->whereBetween('cancel_date', [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                    ->where('status', 'cancelled')
                    ->orderBy('cancel_date', 'DESC')
                    ->get();
        if (!empty($MmtOrders->toArray())) {
            foreach ($MmtOrders as $key => $value) {
                // $room_details = json_decode($value->room_details, 1);
                // $rooms = $room_details[0]['quantity'] .' '. $room_details[0]['name'];
                $rooms = $value->total_rooms .' '. $value->RoomTypeName;
                // $rooms = '';
                // foreach ($room_details as $room) {
                //     $rooms .= $room['quantity'] . ' ' . $room['room_name'] . ',';
                // }
                // $rooms = rtrim($rooms, ',');
                $difference = strtotime($value->end_date) - strtotime($value->start_date);
                $days = round($difference / (60 * 60 * 24));
                $night = ($days == 0) ? 1 : $days;

                $MisHotelData[$value->service_name_id]['data'][] = array(
                    'invoice_id' => $value->order_id,
                    'oderID' => $value->id,
                    'book_date' => date("d-M-Y", strtotime($value->booking_date)),
                    'cancel_date' => date("d-M-Y", strtotime($value->cancel_date)),
                    'cancel_time' => date("h:i a", strtotime($value->last_modified_time)),
                    'guest_name' => $value->customer_name,
                    'guest_phone' => $value->customer_phone,
                    'guest_email' => $value->customer_email,
                    'unit_name' => $value->service_name,
                    'rooms' => $rooms,
                    'check_in' => date("d-M-Y", strtotime($value->start_date)),
                    'check_out' => date("d-M-Y", strtotime($value->end_date)),
                    'nights' => $night,
                    'total_amount' => $value->total_order_price,
                    'refund_amount' => $value->refund_amount,
                    'order_type' => $value->booking_vendor_name,
                    'cancel_voucher' => $value->cancel_voucher,
                    'platform' => 'ota'
                );
                $MisHotelData[$value->service_name_id]['name'] = $value->service_name;
            }
        }

        return view('hotels.hotel-cancel-report', compact('MisHotelData', 'start_date', 'end_date', 'MasterHotel', 'HotelId'));
    }

    public function agentHotelReport(Request $request)
    {
        if (!(parent::checkViewPrivilege(89))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $vender_id = 0;
        $MasterHotelQuery = DB::table("master_hotels"); // MasterHotel::where('status', 'publish');
        if (Auth::user()->access_type == 'vendor') {
            $vender_id = (Auth::user()->role == 2) ? Auth::user()->id : Auth::user()->vendor_id;
            $MasterHotelQuery->where('vender_id', $vender_id);
            if ((Auth::user()->role == 3)) {
                $SubuserAccess = SubuserAccess::where(['user_id' => Auth::user()->id, 'service' => 'hotel'])->pluck('service_id', 'id')->toArray();
                if (!empty($SubuserAccess)) {
                    $MasterHotelQuery->whereIn('id', array_values($SubuserAccess));
                }
            }
        }
        $MasterHotel = $MasterHotelQuery->pluck('id')->toArray();

        $start_date = date("Y-m-d", strtotime('-30 Days'));
        if ($vender_id == 3) {
            $start_date = $this->ecoStartDate;
        }
        $end_date = date("Y-m-d");
        $report_type = 'book_date';
        $MisHotelData = array();

        if (isset($_GET['check_date'])) {
            $report_type = $_GET['report_type'];
            $check_date = explode(' - ', $_GET['check_date']);
            $start_date = date("Y-m-d", strtotime($check_date[0]));
            $end_date = date("Y-m-d", strtotime($check_date[1]));
        }
        $filter_column = ($report_type == 'book_date') ? 'OM.created_at' : 'OM.start_date';
        foreach ($MasterHotel as $hotelId) {
            $Orders = DB::table('order_masters AS OM')
                    ->join('users AS U', 'OM.customer_id', '=', 'U.id')
                    ->select('OM.service_name', 'OM.customer_id', DB::raw('CONCAT(U.first_name, "  ", U.last_name) as agent'), DB::raw('SUM(DATEDIFF(OM.end_date, OM.start_date) * OM.total_rooms) as roomNights'))
                    ->where(['OM.status' => 'completed', 'U.role' => 3, 'U.access_type' => 'agent', 'OM.service_name_id' => $hotelId, 'OM.service_type' => 'hotel'])
                    ->whereBetween($filter_column, [$start_date .' 00:00:00', $end_date .' 23:59:59'])
                    ->groupBy('OM.customer_id')
                    ->get();
            if (!empty($Orders->toArray())) {
                foreach($Orders as $data) {
                    $MisHotelData[$hotelId][] = array(
                        'unit_name' => $data->service_name,
                        'agent_name' => $data->agent,
                        'room_night' => $data->roomNights,
                    );
                }
            }
        }

        return view('hotels.agent-hotel-report', compact('MisHotelData', 'start_date', 'end_date', 'report_type'));
    }

    public function roomMisRequest(Request $request)
    {
        if (!(parent::checkViewPrivilege(72))) {
            Session::flash('success', 'You are not autherised to view this page.');
            return redirect()->back();
        }
        $HotelId = $request->hotel_id;
        $check_date = explode(' - ', $request->check_date);
        $start_date = $check_date[0];
        $end_date = $check_date[1];
        $MasterHotelQry = MasterHotel::where('status', 'publish');
        if ($HotelId != 0) {
            $MasterHotelQry->where('id', $HotelId);
        }
        $MasterHotel = $MasterHotelQry->orderBy('name', 'ASC')->pluck('name', 'id');
        $MisHotelData = array();
        foreach ($MasterHotel as $hotelId => $hotel_name) {
            $hotelRooms = HotelRoom::where(['hotel_id' => $hotelId, 'status' => 'publish'])->pluck('title', 'id')->toArray();
            if (!empty($hotelRooms)) {
                $MisData = array();
                foreach ($hotelRooms as $key => $value) {
                    $MasterInventory = MasterInventory::where('room_id', $key)
                        ->whereBetween('date', [date("Y-m-d", strtotime($start_date)), date("Y-m-d", strtotime($end_date))])
                        ->get();
                    foreach ($MasterInventory as $data) {
                        $MisData[$data->date][$value] = array('initial' => $data->initial_quantity, 'available' => $data->total_available, 'booked' => $data->total_booked);
                    }
                }
            }
            $MisHotelData[$hotel_name] = array('data' => $MisData, 'rooms' => array_values($hotelRooms));
        }



        // $hotelRooms = HotelRoom::where(['hotel_id' => $HotelId, 'status' => 'publish'])->pluck('title', 'id');
        // if (!empty($hotelRooms)) {
        //     $MisData = array();
        //     foreach ($hotelRooms as $key => $value) {
        //         $MasterInventory = MasterInventory::select('date', DB::raw('SUM(total_booked) as totalBook'))
        //             ->where('room_id', $key)
        //             ->where('date', '>=', date("Y-m-d"))
        //             ->groupBy('date')
        //             ->pluck('totalBook', 'date');
        //         foreach ($MasterInventory as $dates => $qty) {
        //             $MisData[$dates][$key] = $qty;
        //         }
        //     }

        return Redirect::to('hotelroom-mis-report')->with(['hotelId' => $HotelId, 'FilterMisHotelData' => $MisHotelData, 'start_date' => $start_date, 'end_date' => $end_date]);
        // } else {
        //     Session::flash('success', 'Unable to get details for the provided hotel.');
        //     return Redirect::to('hotelroom-mis-report')->with('hotelId', $HotelId);
        // }
    }

    public function insertMasterInventory()
    {
        $today = date("Y-m-d");
        //$end_date = date("Y-m-d", strtotime($today .' +120 days'));
        $end_date = date("Y-m-d", strtotime($today .' +90 days'));

        $HotelRooms = HotelRoom::get();
        foreach ($HotelRooms as $value) {
            $inventory = array();
            $MasterHotel = MasterHotel::where('id', $value->hotel_id)->where('vender_id', '!=', 3)->where('vender_id', '!=', 58672)->first();
            if (empty($MasterHotel)) {
                continue;
            }
            // $ExistingInventory = MasterInventory::where('room_id', $value->id)->orderBy('date', 'DESC')->first();
            // if (!empty($ExistingInventory)) {
            //     $today = date("Y-m-d", strtotime($ExistingInventory->date . ' +1 days'));
            // }
            $difference = strtotime($end_date) - strtotime($today);
            $days = ($end_date == $today) ? 0 : round($difference / (60 * 60 * 24));
            $roomPrice = $value->price;
            $count = 0;
            for ($i = 0; $i <= $days; $i++) {
                $date = date("Y-m-d", strtotime($today . ' + ' . $i . ' days'));
                $ExistingInventory = MasterInventory::where(['room_id' => $value->id, 'date' => $date])->first();
                if (empty($ExistingInventory)) {
                        $BlockData = HotelSale::where('hotel_id', $MasterHotel->id)
                        ->where('start_date', '<=', $date)
                        ->where('end_date', '>=', $date)
                        // ->where('room_id', $value->id)
                        ->get()->toarray();
                    if (empty($BlockData)) {
                        $RoomAvailability = HotelAvailability::select(DB::raw('SUM(quantity) AS totBlocked'))->where(['room_id' => $value->id, 'block_date' => $date])->first();
                        $total_blocked = 0;
                        $total_available = $value->quantity;
                        $total_blocked = (!empty($RoomAvailability->totBlocked)) ? $RoomAvailability->totBlocked : 0;
                        $total_available = $value->quantity - $total_blocked;
                        if ($total_available < 0) {
                            $total_available = 0;
                            $total_blocked = $value->quantity;
                        }
                        $inventory[$count] = [
                            'vendor_id' => $MasterHotel->vender_id,
                            'hotel_id' => $MasterHotel->id,
                            'room_id' => $value->id,
                            'date' => $date,
                            'initial_quantity' => $value->quantity,
                            'total_available' => $total_available,
                            'total_booked' => 0,
                            'total_blocked' => $total_blocked,
                            'total_online_completed' => 0,
                            'total_online_pending' => 0,
                            'total_offline_completed' => 0,
                            'total_offline_pending' => 0,
                            'total_tour_booking' => 0,
                            'total_mmt_booking' => 0
                        ];
                        $PricingData = HotelRoomPricing::where(['hotel_id' => $MasterHotel->id, 'room_id' => $value->id, 'start_date' => $date])->first();
                        if (!empty($PricingData)) {
                            if ($PricingData->offer_type == 'minus') {
                                $roomPrice -= $PricingData->offer_percentage;
                            } else {
                                $roomPrice += $PricingData->offer_percentage;
                            }
                        }
                        $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $date])
                                        ->whereRaw("find_in_set('". $value->id ."',rooms)")
                                        ->first();
                        if (!empty($MasterHotel->mmt_hotel_id) && !empty($value->mmt_room_id)) {
                            $DataToSend = '';
                            $InvRateplanData = MmtRatePlans::where(['room_type_code' => $value->mmt_room_id, 'is_active' => 'true'])->first();
                            if (!empty($InvRateplanData)) {
                                if ($InvRateplanData->rate_plan_code && $value->adults > 0) {
                                    $DataToSend .= '<Rate currencyCode="INR" code="'. $InvRateplanData->rate_plan_code .'" rateType="b2c">
                                                <PerOccupancyRates>';
                                    if ($value->adults > 1) {
                                        for ($j = 1; $j <= $value->adults; $j++) {
                                            $DataToSend .= '<PerOccupancy occupancy="'. $j .'" rate="'. $roomPrice .'" />';
                                        }
                                    } else if ($value->adults == 1) {
                                        $DataToSend .= '<PerOccupancy occupancy="1" rate="' . $roomPrice . '" />';
                                    }
                                    $DataToSend .= '</PerOccupancyRates>';

                                    if ($value->extra_bed_allowed > 0 && $value->extra_bed_price > 0) {
                                        $DataToSend .= '<AdditionalGuestRates>
                                                            <AdditionalGuestRate type="Adult" rate="'. $value->extra_bed_price .'" />
                                                            <AdditionalGuestRate type="Child" ageRange="1" rate="0" />
                                                            <AdditionalGuestRate type="Child" ageRange="2" rate="'. $value->extra_bed_price .'" />
                                                            <AdditionalGuestRate type="Child" ageRange="3" rate="'. $value->extra_bed_price .'" />
                                                        </AdditionalGuestRates>';
                                    }
                                    $DataToSend .= '</Rate>';
                                }
                            }
                            $closed = "false";
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                        ->where('block_date', $date)
                                        ->where('rooms', $value->id)
                                        ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                        ->get()->toArray();
                            if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                $closed = "true";
                            }
                            $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                        <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                            <AvailRateUpdate locatorID="1">
                                                <DateRange from="'. $date . '" to="' . $date .'"/>
                                                <Availability code="'. $value->mmt_room_id .'" count="'. $total_available .'" closed="'. $closed .'" />
                                                '. $DataToSend .'
                                            </AvailRateUpdate>
                                        </AvailRateUpdateRQ>';
                            DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $value->id ."', '". $value->mmt_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') ."', 'rate', '". $total_available ."', '". $date ."')");

                            DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $value->id ."', '". $value->yatra_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') ."', 'rate', '". $total_available ."', '". $date ."')");
                        }
                        if (!empty($MasterHotel->ctp_hotel_id) && !empty($value->ctp_room_id)) {
                            $closed = "Open";
                            $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                        ->where('block_date', $date)
                                        ->where('rooms', $value->id)
                                        ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                        ->get()->toArray();
                            if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                $closed = "Close";
                            }
                            $DataToSend = '';
                            $InvRateplanData = CtpRatePlans::where(['room_type_code' => $value->ctp_room_id])->first();
                            if (!empty($InvRateplanData)) {
                                if ($InvRateplanData->rate_plan_code && $value->adults > 0) {
                                    // Availability
                                    $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                <AvailStatusMessage BookingLimit="'. $total_available .'">
                                                    <StatusApplicationControl Start="'. $date .'" End="'. $date .'" InvTypeCode="'. $value->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                    <RestrictionStatus Status="'. $closed .'" />
                                                </AvailStatusMessage>
                                                </AvailStatusMessages>
                                            </OTA_HotelAvailNotifRQ>';
                                    DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $value->id ."', '". $value->ctp_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') ."', 'inventory', '". $total_available ."', '". $date ."')");
                                    // Rate Plan
                                    $base_plan = $additional_plan = '';
                                    if ($value->adults > 1) {
                                        for ($j = 1; $j <= $value->adults; $j++) {
                                            $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="'. $j .'" AmountBeforeTax="'. $roomPrice .'"/>';
                                        }
                                    } else if ($value->adults == 1) {
                                        $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="1" AmountBeforeTax="'. $roomPrice .'"/>';
                                    }
                                    if ($value->extra_bed_allowed > 0 && $value->extra_bed_price > 0) {
                                        $additional_plan .= '<AdditionalGuestAmounts>
                                                                <AdditionalGuestAmount AgeQualifyingCode="10" Amount="'. $value->extra_bed_price .'"/>
                                                                <AdditionalGuestAmount AgeQualifyingCode="8" Amount="'. $value->extra_bed_price .'"/>
                                                                <AdditionalGuestAmount AgeQualifyingCode="6" Amount="0"/>
                                                            </AdditionalGuestAmounts>';
                                    }
                                    $xml = '<OTA_HotelRateAmountNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                <RateAmountMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                    <RateAmountMessage>
                                                        <StatusApplicationControl Start="'. $date .'" End="'. $date .'" InvTypeCode="'. $value->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                        <Rates>
                                                            <Rate>
                                                                <BaseByGuestAmts>
                                                                    '. $base_plan .'
                                                                </BaseByGuestAmts>
                                                                '. $additional_plan .'
                                                            </Rate>
                                                        </Rates>
                                                    </RateAmountMessage>
                                                </RateAmountMessages>
                                            </OTA_HotelRateAmountNotifRQ>';

                                    DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $value->id ."', '". $value->ctp_room_id . "', '". $xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $total_available ."', '". $date ."')");
                                }
                            }
                        }
                    }
                }
                $count++;
            }
            $MasterInventory = MasterInventory::insert($inventory);
        }
        echo "Inventory added sussceefully.";
        exit;
    }

    public function insertCustomInventory($vendor_id = null, $start_date = null, $end_date = null, $hotel_id = null)
    {
        $today = date("Y-m-d", strtotime($start_date));
        $end_date = date("Y-m-d", strtotime($end_date));
        $AllHotelQry = MasterHotel::where('vender_id', $vendor_id);
        if (!is_null($hotel_id) && $hotel_id != 0) {
            $AllHotelQry->where('id', $hotel_id);
        }
        $AllHotel = $AllHotelQry->get();
        if ($end_date >= $today && !empty($AllHotel->toArray())) {
            $difference = strtotime($end_date) - strtotime($today);
            $days = ($end_date == $today) ? 0 : round($difference / (60 * 60 * 24));
            foreach ($AllHotel as $MasterHotel) {
                $HotelRooms = HotelRoom::where('hotel_id', $MasterHotel->id)->get();
                foreach ($HotelRooms as $value) {
                    $inventory = array();
                    $ExistingInventory = MasterInventory::where('room_id', $value->id)->where('date', '>=', $today)->pluck('room_id', 'date')->toArray();
                    $count = 0;
                    $roomPrice = $value->price;
                    for ($i = 0; $i <= $days; $i++) {
                        $date = date("Y-m-d", strtotime($today . ' + ' . $i . ' days'));

                        if (!array_key_exists($date, $ExistingInventory)) {
                            $BlockData = HotelSale::where('hotel_id', $MasterHotel->id)
                                ->where('start_date', '<=', $date)
                                ->where('end_date', '>=', $date)
                                // ->where('room_id', $value->id)
                                ->get()->toarray();
                            if (empty($BlockData)) {
                                $RoomAvailability = HotelAvailability::select(DB::raw('SUM(quantity) AS totBlocked'))->where(['room_id' => $value->id, 'block_date' => $date])->first();
                                $total_blocked = 0;
                                $total_available = $value->quantity;
                                $total_blocked = (!empty($RoomAvailability->totBlocked)) ? $RoomAvailability->totBlocked : 0;
                                $total_available = $value->quantity - $total_blocked;
                                if ($total_available < 0) {
                                    $total_available = 0;
                                    $total_blocked = $value->quantity;
                                }
                                $inventory[$count] = [
                                    'vendor_id' => $MasterHotel->vender_id,
                                    'hotel_id' => $MasterHotel->id,
                                    'room_id' => $value->id,
                                    'date' => $date,
                                    'initial_quantity' => $value->quantity,
                                    'total_available' => $total_available,
                                    'total_booked' => 0,
                                    'total_blocked' => $total_blocked,
                                    'total_online_completed' => 0,
                                    'total_online_pending' => 0,
                                    'total_offline_completed' => 0,
                                    'total_offline_pending' => 0,
                                    'total_tour_booking' => 0,
                                    'total_mmt_booking' => 0
                                ];
                                $PricingData = HotelRoomPricing::where(['hotel_id' => $MasterHotel->id, 'room_id' => $value->id, 'start_date' => $date])->first();
                                if (!empty($PricingData)) {
                                    if ($PricingData->offer_type == 'minus') {
                                        $roomPrice -= $PricingData->offer_percentage;
                                    } else {
                                        $roomPrice += $PricingData->offer_percentage;
                                    }
                                }
                                $FullBlockData = BlockedHotel::where(['hotel_id' => $MasterHotel->id, 'block_date' => $date])
                                                    ->whereRaw("find_in_set('". $value->id ."',rooms)")
                                                    ->first();
                                if (!empty($MasterHotel->mmt_hotel_id) && !empty($value->mmt_room_id)) {
                                    $DataToSend = '';
                                    $InvRateplanData = MmtRatePlans::where(['room_type_code' => $value->mmt_room_id, 'is_active' => 'true'])->first();
                                    if (!empty($InvRateplanData)) {
                                        if ($InvRateplanData->rate_plan_code && $value->adults > 0) {
                                            $DataToSend .= '<Rate currencyCode="INR" code="'. $InvRateplanData->rate_plan_code .'" rateType="b2c">
                                                        <PerOccupancyRates>';
                                            if ($value->adults > 1) {
                                                for ($j = 1; $j <= $value->adults; $j++) {
                                                    $DataToSend .= '<PerOccupancy occupancy="'. $j .'" rate="'. $roomPrice .'" />';
                                                }
                                            } else if ($value->adults == 1) {
                                                $DataToSend .= '<PerOccupancy occupancy="1" rate="' . $roomPrice . '" />';
                                            }
                                            $DataToSend .= '</PerOccupancyRates>';

                                            if ($value->extra_bed_allowed > 0 && $value->extra_bed_price > 0) {
                                                $DataToSend .= '<AdditionalGuestRates>
                                                                    <AdditionalGuestRate type="Adult" rate="'. $value->extra_bed_price .'" />
                                                                    <AdditionalGuestRate type="Child" ageRange="1" rate="0" />
                                                                    <AdditionalGuestRate type="Child" ageRange="2" rate="'. $value->extra_bed_price .'" />
                                                                    <AdditionalGuestRate type="Child" ageRange="3" rate="'. $value->extra_bed_price .'" />
                                                                </AdditionalGuestRates>';
                                            }
                                            $DataToSend .= '</Rate>';
                                        }
                                    }
                                    $closed = "false";
                                    $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                ->where('block_date', $date)
                                                ->where('rooms', $value->id)
                                                ->whereRaw("(platform LIKE 'all' OR platform LIKE 'mmt')")
                                                ->get()->toArray();
                                    if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                        $closed = "true";
                                    }
                                    $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                                <AvailRateUpdateRQ hotelCode="'. $MasterHotel->mmt_hotel_id .'" timeStamp="'. time() .'">
                                                    <AvailRateUpdate locatorID="1">
                                                        <DateRange from="'. $date . '" to="' . $date .'"/>
                                                        <Availability code="'. $value->mmt_room_id .'" count="'. $total_available .'" closed="'. $closed .'" />
                                                        '. $DataToSend .'
                                                    </AvailRateUpdate>
                                                </AvailRateUpdateRQ>';
                                    DB::insert("INSERT INTO `mmt_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('custom_inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->mmt_hotel_id ."', '". $value->id ."', '". $value->mmt_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $total_available ."', '". $date ."')");

                                    DB::insert("INSERT INTO `yatra_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('custom_inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->yatra_hotel_id ."', '". $value->id ."', '". $value->yatra_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $total_available ."', '". $date ."')");
                                }
                                if (!empty($MasterHotel->ctp_hotel_id) && !empty($value->ctp_room_id)) {
                                    $closed = "Open";
                                    $BlockedMmt = BlockedMmtInventory::where('hotel_id', $MasterHotel->id)
                                                ->where('block_date', $date)
                                                ->where('rooms', $value->id)
                                                ->whereRaw("(platform LIKE 'all' OR platform LIKE 'cleartrip')")
                                                ->get()->toArray();
                                    if (!empty($FullBlockData) || !empty($BlockedMmt)) {
                                        $closed = "Close";
                                    }
                                    $DataToSend = '';
                                    $InvRateplanData = CtpRatePlans::where(['room_type_code' => $value->ctp_room_id])->first();
                                    if (!empty($InvRateplanData)) {
                                        if ($InvRateplanData->rate_plan_code && $value->adults > 0) {
                                            // Availability
                                            $Xml = '<OTA_HotelAvailNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                        <AvailStatusMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                        <AvailStatusMessage BookingLimit="'. $total_available .'">
                                                            <StatusApplicationControl Start="'. $date .'" End="'. $date .'" InvTypeCode="'. $value->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                            <RestrictionStatus Status="'. $closed .'" />
                                                        </AvailStatusMessage>
                                                        </AvailStatusMessages>
                                                    </OTA_HotelAvailNotifRQ>';
                                            DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $value->id ."', '". $value->ctp_room_id . "', '". $Xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'inventory', '". $total_available ."', '". $date ."')");
                                            // Rate Plan
                                            $base_plan = $additional_plan = '';
                                            if ($value->adults > 1) {
                                                for ($j = 1; $j <= $value->adults; $j++) {
                                                    $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="'. $j .'" AmountBeforeTax="'. $roomPrice .'"/>';
                                                }
                                            } else if ($value->adults == 1) {
                                                $base_plan .= '<BaseByGuestAmt AgeQualifyingCode="10" NumberOfGuests="1" AmountBeforeTax="'. $roomPrice .'"/>';
                                            }
                                            if ($value->extra_bed_allowed > 0 && $value->extra_bed_price > 0) {
                                                $additional_plan .= '<AdditionalGuestAmounts>
                                                                        <AdditionalGuestAmount AgeQualifyingCode="10" Amount="'. $value->extra_bed_price .'"/>
                                                                        <AdditionalGuestAmount AgeQualifyingCode="8" Amount="'. $value->extra_bed_price .'"/>
                                                                        <AdditionalGuestAmount AgeQualifyingCode="6" Amount="0"/>
                                                                    </AdditionalGuestAmounts>';
                                            }
                                            $xml = '<OTA_HotelRateAmountNotifRQ xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0" EchoToken="1234">
                                                        <RateAmountMessages HotelCode="'. $MasterHotel->ctp_hotel_id .'">
                                                            <RateAmountMessage>
                                                                <StatusApplicationControl Start="'. $date .'" End="'. $date .'" InvTypeCode="'. $value->ctp_room_id .'" RatePlanCode="'. $InvRateplanData->rate_plan_code .'" />
                                                                <Rates>
                                                                    <Rate>
                                                                        <BaseByGuestAmts>
                                                                            '. $base_plan .'
                                                                        </BaseByGuestAmts>
                                                                        '. $additional_plan .'
                                                                    </Rate>
                                                                </Rates>
                                                            </RateAmountMessage>
                                                        </RateAmountMessages>
                                                    </OTA_HotelRateAmountNotifRQ>';

                                            DB::insert("INSERT INTO `ctp_availability_logs`(`request_source`, `vendor_id`, `hotel_id`, `hotel_code`, `room_id`, `room_code`, `request_data`, `status`, `created_at`, `request_type`, `quantity`, `date`) VALUES ('inventory_cron', '". $MasterHotel->vender_id ."', '". $MasterHotel->id ."', '". $MasterHotel->ctp_hotel_id ."', '". $value->id ."', '". $value->ctp_room_id . "', '". $xml ."', '0', '" . date('Y-m-d H:i:s') . "', 'rate', '". $total_available ."', '". $date ."')");
                                        }
                                    }
                                }
                            }
                        }
                        $count++;
                    }
                    $MasterInventory = MasterInventory::insert($inventory);
                }
            }
        }
        echo "Inventory added sussceefully.";
        exit;
    }
}
