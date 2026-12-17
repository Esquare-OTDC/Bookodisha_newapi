<?php

namespace App\Http\Controllers\YatraDham;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use App\MasterInventory;
use App\BlockedHotel;

class YatraController extends Controller
{
    public $site;
    public $frontendUrl;

    public function __construct(Request $request) {
        $this->site = (env('APP_ENV') == 'local') ? env('TEST_URL') : env('APP_URL') .'/';
        $this->frontendUrl = (env('APP_ENV') == 'local') ? env('FRONTEND_TEST_URL') : env('FRONTEND_URL');
    }

    public function index()
    {
        return response()->json(['message' => 'YatraDham API is working!'], 200);
    }

    public function updateBookingStatus(Request $request){

         // Get raw XML request body
        $xmlContent = $request->getContent();

        // Convert XML into SimpleXML object
        $xml = simplexml_load_string($xmlContent);

        if ($xml === false) {
            return response()->json([
                'message' => 'Invalid XML request',
                'raw_content' => $xmlContent
            ], 400);
        }



        $OrderDetailsData = array();
        // Convert XML into array
        $OrderDetailsData = json_decode(json_encode($xml), true);

        // Step 4: Laravel validation
        $validator = Validator::make($OrderDetailsData, [
            'Booking'=>'required|array',
            'Booking.Id' => 'required|string',
            'Booking.HotelName' => 'required|string',
            'Booking.HotelCode' => 'required|string',
            'Booking.GuestName' => 'required|string',
            'Booking.BookingDate' => 'required|date',
            'Booking.CheckInDate' => 'required|date_format:Y-m-d',
            'Booking.CheckoutDate' => 'required|date_format:Y-m-d',
            'Booking.NumberOfNights' => 'required|integer',
            'Booking.RoomTypeName' => 'required|string',
            'Booking.RoomTypeCode' => 'required|string',
            'Booking.RatePlanName' => 'required|string',
            'Booking.RatePlanCode' => 'required|string',
            'Booking.NumberofRooms' => 'required|integer',
            'Booking.BookingRefundAmount' => 'required|integer',
            'Booking.Price' => 'required|numeric',
            'Booking.BookingStatus' => 'required|string',
            'Booking.VendorBookingId' => 'required|string',
            'Booking.BookingVendorName' => 'required|string',
            'Booking.ContractType' => 'required|string',
            'Booking.Currency' => 'nullable|array',
            'Booking.PriceDetails' => 'required|array',
            'Booking.RoomStay' => 'required|array',
            'Booking.Inclusions' => 'required|array',
            'Booking.CancellationPolicy' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()->first()
            ], 422);
        }
        $responseData = (object)$OrderDetailsData;
        $OrderMaster = array();

        $OrderMaster['VendorBookingId'] = $OrderDetailsData['Booking']['VendorBookingId'];
        $OrderMaster['start_date'] = date("Y-m-d", strtotime($OrderDetailsData['Booking']['CheckInDate']));
        $OrderMaster['end_date'] = date("Y-m-d", strtotime($OrderDetailsData['Booking']['CheckoutDate']));
        $OrderMaster['booking_date'] = date("Y-m-d H:i:s", strtotime($OrderDetailsData['Booking']['BookingDate']));
        $OrderMaster['total_rooms'] = $OrderDetailsData['Booking']['NumberofRooms'];

        $OrderMaster['NumberOfNights'] = $OrderDetailsData['Booking']['NumberOfNights'];
        $OrderMaster['RoomTypeName'] = $OrderDetailsData['Booking']['RoomTypeName'];
        $OrderMaster['RoomTypeCode'] = $OrderDetailsData['Booking']['RoomTypeCode'];
        $OrderMaster['room_details'] = json_encode($OrderDetailsData['Booking']['PriceDetails']['RoomBreakup']);

        $OrderMaster['total_order_price'] = $OrderDetailsData['Booking']['Price'];
        $OrderMaster['last_modified_time'] = date("Y-m-d H:i:s", strtotime($OrderDetailsData['Booking']['LastModifiedTime']));
        $OrderMaster['status'] = $OrderDetailsData['Booking']['BookingStatus'];
        /*$OrderMaster['total_tcs_amount'] = $OrderDetailsData['Booking']['PriceDetails']['TotalTcsAmount'];
        $OrderMaster['payat_hotel_amount'] = $OrderDetailsData['Booking']['PriceDetails']['PayAtHotelAmount'];
        $OrderMaster['tax_payat_hotel_amount'] = $OrderDetailsData['Booking']['PriceDetails']['TaxPayAtHotelAmount'];
        $OrderMaster['total_payat_hotel_amount'] = $OrderDetailsData['Booking']['PriceDetails']['TotalPayAtHotelAmount'];*/
        $OrderMaster['tax_payable_at_hotel'] = $OrderDetailsData['Booking']['TaxPayableAtHotel'];
        $OrderMaster['Contract_type'] = $OrderDetailsData['Booking']['ContractType'];
        if (isset($OrderDetailsData['Booking']['RoomStay']['Room']['Adult'])) {
            $OrderMaster['total_adults'] = $OrderDetailsData['Booking']['RoomStay']['Room']['Adult'];
            $OrderMaster['total_child'] = $OrderDetailsData['Booking']['RoomStay']['Room']['Child'];
        } else {
            $adult = $child = 0;
            foreach ($OrderDetailsData['Booking']['RoomStay']['Room'] as $occp) {
                $adult += $occp['Adult'];
                $child += $occp['Child'];
            }
            $OrderMaster['total_adults'] = $adult;
            $OrderMaster['total_child'] = $child;
        }
        $OrderMaster['total_guests'] = $OrderMaster['total_adults'] + $OrderMaster['total_child'];
        $OrderMaster['VendorBookingId'] = $OrderDetailsData['Booking']['VendorBookingId'];
        $guest_data = ($OrderMaster['total_child'] > 0) ? $OrderMaster['total_adults'] .' adult , '. $OrderMaster['total_child'] .' child' : $OrderMaster['total_adults'] .' adult';

        if ($OrderMaster['status'] == 'confirmed') {
            $OrderMaster['response'] = json_encode($OrderDetailsData);
        }

        if ($OrderMaster['status'] == 'cancelled') {
            $OrderMaster['cancel_date'] = $OrderMaster['last_modified_time'];
            $OrderMaster['cancel_response'] = json_encode($OrderDetailsData);
        }

        $roomCode = $OrderDetailsData['Booking']['RoomTypeCode'];

        $daybreakup = $OrderDetailsData['Booking']['PriceDetails']['DayRoomBreakup']['Day'];

        $sub_total = $gst = 0;
        $vendorsId = DB::table('yatra_hotel_table')->where('hotel_code', $OrderDetailsData['Booking']['HotelCode'])->first();
        $vendorsId = $vendorsId ? (array) $vendorsId : [];
        if (!empty($vendorsId)) {
            $OrderMaster['vendor_id'] = $vendorsId['vendor_id'];
        } else {
            $OrderMaster['vendor_id'] = 1;
        }

        $MasterHotel = DB::table('master_hotels')->where('yatra_hotel_id', $OrderDetailsData['Booking']['HotelCode'])->first();
        $MasterHotel = $MasterHotel ? (array) $MasterHotel : [];

        $OrderMaster['booking_vendor_name'] = $OrderDetailsData['Booking']['BookingVendorName'];
        $OrderMaster['customer_name'] = $OrderDetailsData['Booking']['GuestName'];
        $OrderMaster['customer_email'] = $OrderDetailsData['Booking']['GuestName'];
        $OrderMaster['pay_at_hotel_flag'] = $OrderDetailsData['Booking']['PayAtHotelFlag'];
        $OrderMaster['service_name'] = $MasterHotel['name'];
        $OrderMaster['hotel_code'] = $OrderDetailsData['Booking']['HotelCode'];
        $OrderMaster['order_id'] = $OrderDetailsData['Booking']['Id'];
        $OrderMaster['refund_amount'] = $OrderDetailsData['Booking']['BookingRefundAmount'];
        $OrderMaster['service_name_id'] = $MasterHotel['id'];
        DB::beginTransaction();

        $keyArr = array_keys($daybreakup);
        if(isset($daybreakup['@attributes'])){
            $daybreakup =  $OrderDetailsData['Booking']['PriceDetails']['DayRoomBreakup'];
        }
        try{
            // Manage inventory loop
            foreach ($daybreakup as $key => $value) {
                $date_data = json_decode(json_encode($value), 1);
                
                $checkdate = date("Y-m-d", strtotime($date_data['@attributes']['date']));
                $rooms = $value['Room'];
                if (isset($value['Room'])) {
                    $rooms = isset($value['Room'][0]) ? $value['Room'] : [$value['Room']];
                }
                $roomCount = 0;
                foreach ($rooms as $key2 => $r_data) {
                    //$r_data = $rooms;
                    //$r_data['@attributes']['number'] = 1;
                    $roomCount = 1;
                    $sub_total += $r_data['OriginalNettAmount'] + $r_data['Commission'];
                    $gst += $r_data['TaxAmount'];
                    if ( $OrderMaster['status'] == 'confirmed' || ($OrderMaster['status'] == 'cancelled') ) {
                        $HotelRoomData = DB::table('hotel_rooms')->where('yatra_room_id',$roomCode)->first();

                        if (!empty($HotelRoomData)) {
                            // master_inventory
                            $HotelRoomData = $HotelRoomData ? (array) $HotelRoomData : [];
                            if ($OrderMaster['status'] == 'confirmed') {
                                //$number = (int) $r_data['@attributes']['number'];
                                $number = (int) $roomCount;

                                Log::info('confirmed inventory: '.$checkdate.' || ' . $number);

                                DB::table('master_inventory')
                                ->where('room_id', $HotelRoomData['id'])
                                ->where('date', $checkdate)
                                ->update([
                                    'total_booked'      => DB::raw("total_booked + {$number}"),
                                    'total_available'   => DB::raw("total_available - {$number}"),
                                    'total_yatra_booking' => DB::raw("total_yatra_booking + {$number}"),
                                    'updated_at'        => now(),
                                ]);
                            } elseif ($OrderMaster['status'] == 'cancelled') {
                                //$number = (int) $r_data['@attributes']['number'];
                                $number = (int) $roomCount;
                                Log::info('cancelled inventory: '.$checkdate.' || ' . $number);
                                DB::table('master_inventory')
                                ->where('room_id', $HotelRoomData['id'])
                                ->where('date', $checkdate)
                                ->update([
                                    'total_booked'      => DB::raw("total_booked - {$number}"),
                                    'total_available'   => DB::raw("total_available + {$number}"),
                                    'total_yatra_booking' => DB::raw("total_yatra_booking - {$number}"),
                                    'updated_at'        => now(),
                                ]);
                            }
                        }
                    }
                }
            }

            $days = 0;
            if ($OrderMaster['start_date'] == $OrderMaster['end_date']) {
                $days = 1;
            } else {
                $difference = strtotime($OrderMaster['end_date']) - strtotime($OrderMaster['start_date']);
                $days = round($difference / (60 * 60 * 24));
            }


            if ($OrderMaster['status'] == 'confirmed') {

                $OrderCountData = DB::table('yatra_order_masters')
                    ->where('service_name_id', $OrderMaster['service_name_id'])
                    ->where('fetch_status', 1)
                    ->selectRaw('COUNT(id) AS totalOrder')
                    ->first();

                $totalOrder = $OrderCountData->totalOrder;
                $invoice_serial = '';
                if ($totalOrder == 0) {
                    $invoice_serial = $MasterHotel['serial_prefix'] .'Y01';
                } else {
                    $LastInvoiceId = (int)$totalOrder + 1;
                    $invoice_serial = $MasterHotel['serial_prefix'] .'Y0'. $LastInvoiceId;
                }
                $OrderMaster['invoice_id'] = $invoice_serial;
            }

            $HotelRoom = DB::table('hotel_rooms')->where('yatra_room_id', $roomCode)->first();
            $HotelRoom = $HotelRoom ? (array) $HotelRoom : [];
            if ( $OrderMaster['status'] == 'confirmed' || ($OrderMaster['status'] == 'cancelled') ) {
                for ($i = 0; $i < $days; $i++) {
                    $checkInDate = date("Y-m-d", strtotime($OrderMaster['start_date'] . ' + ' . $i . ' days'));


                    $MasterInventory = DB::table('master_inventory')->where('room_id', $HotelRoom['id'])->where('date', $checkInDate)->first();
                    $MasterInventory = $MasterInventory ? (array) $MasterInventory : [];

                    if (!empty($MasterHotel['yatra_hotel_id']) && !empty(!empty($HotelRoom['yatra_room_id'])) && !empty($MasterInventory)) {
                        $closed = "false";

                        $FullBlockQry = DB::table('blocked_hotels')
                            ->where('hotel_id', $MasterHotel['id'])
                            ->where('block_date', $checkInDate)
                            ->whereRaw("FIND_IN_SET('" . $HotelRoom['id'] . "', rooms)")
                            ->get();

                        $BlockedMmtQry = DB::table('blocked_yatra_inventory')
                            ->where('hotel_id', $MasterHotel['id'])
                            ->where('block_date', $checkInDate)
                            ->where('rooms', $HotelRoom['id'])
                            ->where(function ($query) {
                                $query->where('platform', 'all')
                                    ->orWhere('platform', 'yatra');
                            })
                            ->get();
                        if ($FullBlockQry->count() > 0 || $BlockedMmtQry->count() > 0) {
                            $closed = "true";
                        }
                        $MasterInventory['total_available'] = ($MasterInventory['total_available'] < 0) ? 0 : $MasterInventory['total_available'];
                        $Xml = '<?xml version="1.0" encoding="UTF-8" ?>
                                        <AvailRateUpdateRQ hotelCode="' . $MasterHotel['yatra_hotel_id'] . '" timeStamp="' . time() . '">
                                            <AvailRateUpdate locatorID="1">
                                                <DateRange from="' . $checkInDate . '" to="' . $checkInDate . '"/>
                                                <Availability code="' . $HotelRoom['yatra_room_id'] . '" count="' . $MasterInventory['total_available'] . '" closed="' . $closed . '" />
                                            </AvailRateUpdate>
                                        </AvailRateUpdateRQ>';

                        Log::info('XML inventory: '.$checkInDate.' || ' . $MasterInventory['total_available']);

                        DB::table('yatra_availability_logs')->insert([
                            'request_source'    => 'yatra_booking',
                            'vendor_id'         => $MasterHotel['vender_id'],
                            'hotel_id'          => $MasterHotel['id'],
                            'hotel_code'        => $MasterHotel['yatra_hotel_id'],
                            'room_id'           => $HotelRoom['id'],
                            'room_code'         => $HotelRoom['yatra_room_id'],
                            'request_data'      => $Xml,
                            'yatra_request_data'=> $xmlContent,
                            'status'            => 0,
                            'created_at'        => date('Y-m-d H:i:s'),
                            'request_type'      => 'inventory',
                            'quantity'          => $MasterInventory['total_available'],
                            'date'              => $MasterInventory['date'],
                        ]);
                    }
                }
            }

            $OrderMaster['sub_total_price'] = $sub_total;
            $OrderMaster['tax_amount'] = $gst;
            $Subject = $Message = '';
            $HotelInvoiceQry = DB::table('email_templates')->where('ref_code', 'OTABookingToAdmin')->first();
            $HotelInvoiceQry = $HotelInvoiceQry ? (array) $HotelInvoiceQry : [];
            $frontUrl  = $this->frontendUrl;
            if (!empty($HotelInvoiceQry)) {
                $HotelInvoice = $HotelInvoiceQry;

                $sub_text = ($OrderMaster['status'] == 'confirmed') ? 'Confirmation' : 'Cancellation';
                $Subject = $OrderMaster['booking_vendor_name'] .' '. $HotelInvoice['subject'] .' '. $sub_text .' - '. $OrderMaster['service_name'] .' - Booking ID - '. $OrderMaster['order_id'];
                $bookingText = ($OrderMaster['status'] == 'confirmed') ? 'A new booking from <b>'. $OrderMaster['booking_vendor_name'] .'</b> received with following details.' : 'This booking from <b>'. $OrderMaster['booking_vendor_name'] .'  cancelled</b>.';
                $refund_amount = ($OrderMaster['status'] == 'confirmed') ? '' : '<tr><td>Refund Amount</td><td>: '. number_format($OrderMaster['refund_amount'], 2) .'</td></tr>';

                $Message = str_replace(array("~site_url~", "~bookingtext~", "~bookingid~", "~bookingsource~", "~bookingdate~", "~servicename~", "~roomdetails~", "~startdate~", "~enddate~", "~customername~", "~totalamount~", "~website_url~", "~mmtbookingid~", "~guestdata~", "~refundamount~"),
                        array($this->site, $bookingText, $OrderMaster['order_id'], $OrderMaster['booking_vendor_name'], date("d-m-Y h:i a", strtotime($OrderMaster['booking_date'])), $OrderMaster['service_name'], $OrderMaster['total_rooms'] .' '. $OrderMaster['RoomTypeName'], date("d-m-Y", strtotime($OrderMaster['start_date'])), date("d-m-Y", strtotime($OrderMaster['end_date'])), $OrderMaster['customer_name'], number_format($OrderMaster['total_order_price'], 2), $frontUrl, $OrderMaster['VendorBookingId'], $guest_data, $refund_amount), $HotelInvoice['source']);
                if ($OrderMaster['status'] == 'confirmed') {
                    $OrderMaster['invoice'] = $Message;
                } else {
                    $OrderMaster['cancel_voucher'] = $Message;
                }
            }

            $OrderMaster['fetch_status'] = 1;
            $OrderMaster['updated_at'] = now();
            $update = DB::table('yatra_order_masters')->where('order_id', $OrderMaster['order_id'])->first();
            if ($update) {
                DB::table('yatra_order_masters')->where('order_id', $OrderMaster['order_id'])->update($OrderMaster);
            } else {
                $OrderMaster['created_at'] = now();
                DB::table('yatra_order_masters')->insert($OrderMaster);
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error occurred while updating booking status: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Error occurred while updating booking status'. $e->getMessage(),
            ], 500);
        }

        $admin = DB::table('users')->where('role', 1)->first();
        $Vendor = DB::table('users')->where('id', $MasterHotel['vender_id'])->first();
        $admin = $admin ? (array) $admin : [];
        $Vendor = $Vendor ? (array) $Vendor : [];
        $To = $Vendor['email'];
        $receipent = array($admin['email']);
        $service_mail = $MasterHotel['contact_email'];
        if (!empty($MasterHotel['additional_email'])) {
            $service_mail = !empty($service_mail) ? $service_mail .','. $MasterHotel['additional_email'] : $MasterHotel['additional_email'];
        }
        if (!empty($service_mail) && $MasterHotel['vender_id'] != 3) {
            $receipent = array_merge($receipent, explode(',', $service_mail));
        }
        try {
            Mail::to($To)->bcc($receipent)->send(new \App\Mail\RegistrationMailUser($Message, $Subject));
        } catch (\Exception $e) {
            return response()->json([
                'status' => true,
                'message' => 'Booking status updated successfully! but email failed to send',
            ], 200);
        }


        return response()->json([
            'status' => true,
            'message' => 'Booking status updated successfully!',
        ], 200);
    }


    public function checInventoryHotel(Request $request){

        // Get raw XML request body
        $xmlContent = $request->getContent();

        // Convert XML into SimpleXML object
        $xml = simplexml_load_string($xmlContent);

        if ($xml === false) {
            return response()->json([
                'message' => 'Invalid XML request',
                'raw_content' => $xmlContent
            ], 400);
        }

        $OrderDetailsData = array();
        // Convert XML into array
        $OrderDetailsData = json_decode(json_encode($xml), true);

        // Step 4: Laravel validation
        $validator = Validator::make($OrderDetailsData, [
            'HotelName' => 'required|string',
            'HotelCode' => 'required|string',
            'RoomTypeName' => 'required|string',
            'RoomTypeCode' => 'required|string',
            'CheckInDate' => 'required|date_format:Y-m-d',
            'CheckoutDate' => 'required|date_format:Y-m-d',
            'TotalRoom'=>'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first()
            ], 422);
        }

        $hotelCode = $OrderDetailsData['HotelCode'];
        $roomCode = $OrderDetailsData['RoomTypeCode'];
        $totalRooms = $OrderDetailsData['TotalRoom'];
        $checkInDate = date("Y-m-d", strtotime($OrderDetailsData['CheckInDate']));
        $checkoutDate = date("Y-m-d", strtotime($OrderDetailsData['CheckoutDate']));

        $days = 0;
        if ($checkInDate != '' && $checkoutDate != '') {
            if ($checkInDate == $checkoutDate) {
                $days = 1;
            } else {
                $difference = strtotime($checkoutDate) - strtotime($checkInDate);
                $days = round($difference / (60 * 60 * 24));
            }
        }

        $MasterHotel = DB::table('master_hotels')->where('yatra_hotel_id', $hotelCode)->first();
        if(!$MasterHotel){
            return response()->json([
                'status'=>false,
                'message'=>'No hotel found.'
            ], 404);
        }

        $HotelRoom = DB::table('hotel_rooms')->where('yatra_room_id', $roomCode)->where('hotel_id', $MasterHotel->id)->first();

        $blockEndDate = ($checkInDate == $checkoutDate) ? $checkoutDate : date("Y-m-d", strtotime($checkoutDate .'-1 Days'));

        $BlockedHotel = BlockedHotel::where('hotel_id', $MasterHotel->id)
                ->whereBetween('block_date', [date("Y-m-d", strtotime($checkInDate)), $blockEndDate])
                ->pluck('rooms')->toArray();

        $BlockedRooms = array();
        if(!empty($BlockedHotel)) {
            $BlockedRoomsStr = implode(",", $BlockedHotel);
            $BlockedRooms = explode(",", $BlockedRoomsStr);
            $BlockedRooms = array_unique($BlockedRooms);
        }

        if( !empty($BlockedRooms) && in_array($HotelRoom->id, $BlockedRooms)) {
            return response()->json([
                'status' => false,
                'message' => 'The requested room is blocked for the selected dates.',
            ], 409);
        }

        $room_quantity = array();
        for($i = 0; $i < $days; $i++) {
            $checkDate = date("Y-m-d", strtotime($checkInDate .' + '. $i .' days'));
            $MasterInventory = MasterInventory::where(["date" => $checkDate,'room_id' => $HotelRoom->id])->first();
            $total_available = !empty($MasterInventory) ? $MasterInventory->total_available : 0;
            if($total_available > $totalRooms){
                array_push($room_quantity, $total_available);
            }else{
                return response()->json([
                    'status' => false,
                    'message' => 'Insufficient inventory for the requested dates. On '. $checkDate .', only '. $total_available .' rooms are available.',
                ], 409);
            }
        }
        $min_available = min($room_quantity);
        if($min_available < $totalRooms){
            return response()->json([
                'status' => false,
                'message' => 'Insufficient inventory for the requested dates. Only '. $min_available .' rooms are available.',
            ], 409);
        }
        return response()->json([
            'status' => true,
            'message' => 'Sufficient inventory available for the requested dates.',
        ], 200);

    }

    public function yatraDhamUpdates(){
        $yatraLogs = DB::table('yatra_availability_logs')->where('status', 0)->get();
        $response = array();
        if($yatraLogs->count() > 0){
            foreach($yatraLogs as $log){
                $resp = $this->syncYatraDham($log->request_data);
                 $response[] = $resp;
                 $response['json_decode'][] = json_decode($resp, 1);
                 $yatra_response = json_decode($resp, 1);
                // Log::info('Yatra Inventory Update Response: ' . json_encode($response));
                if($yatra_response['SuccessRS']['status'] == 'success'){
                    
                    DB::table('yatra_availability_logs')->where('id', $log->id)->update(['status' => '1', 'response' => $yatra_response]);
                }else{
                    DB::table('yatra_availability_logs')->where('id', $log->id)->update(['response' => $yatra_response]);
                }
            }
        }
        return response()->json([
            'status' => true,
            'message' => 'Yatra inventory updates processed successfully.',
            'response' => $response
        ], 200);
    }

    public function syncYatraDham($Data){
        require_once public_path('paytm_lib/config_paytm.php');
        if(PAYTM_ENVIRONMENT == 'PROD') {
            $serverUrl = 'https://pms.yatradham.org/api/otdc/fetch_update_data';
            $channel_token = 'ef142cab38cbb2e8d923968d18a6a1351d5f9b377d21c98514e74225e78143d9';
        } else {
            $serverUrl = 'https://li.ydrooms.space/api/otdc/fetch_update_data';
            $channel_token = 'a480459a8f467d6e211b8b5cm';
        }

        $serverUrl = 'https://pms.yatradham.org/api/otdc/fetch_update_data';
        $channel_token = 'ef142cab38cbb2e8d923968d18a6a1351d5f9b377d21c98514e74225e78143d9';
        
        $headers = [
            'Content-Type: application/xml',
            'Accept: application/xml',
            'X-API-Key: ' . $channel_token,
        ];

        $connection = curl_init();
        //set the server we are using (could be Sandbox or Production server)
        curl_setopt($connection, CURLOPT_URL, $serverUrl);
        // send User-Agent
        curl_setopt($connection, CURLOPT_USERAGENT, 'OTDC-ChannelManager/1.0');
        //stop CURL from verifying the peer's certificate
        curl_setopt($connection, CURLOPT_SSL_VERIFYPEER, 0);
        curl_setopt($connection, CURLOPT_SSL_VERIFYHOST, 0);
        //set the headers using the array of headers
        curl_setopt($connection, CURLOPT_HTTPHEADER, $headers);
        //set method as POST
        curl_setopt($connection, CURLOPT_POST, 1);
        //set it to return the transfer as a string from curl_exec
        curl_setopt($connection, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($connection, CURLOPT_POSTFIELDS, $Data);
        $responseJson = curl_exec($connection);
        //$responseData = simplexml_load_string($responseJson);
        //pr($responseData);
        if (curl_errno($connection)) {
            echo $error_msg = curl_error($connection);
        }
        curl_close($connection);

        return $responseJson;
    }

    public function getHotelRoomsDetails(Request $request){
        $validator = Validator::make($request->all(), [
            'hotel_code' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors()
            ], 422);
        }

        $hotelCode = $request->input('hotel_code');
        $MasterHotel = DB::table('master_hotels')->select('id','mmt_hotel_id as hotel_code','name')->where('yatra_hotel_id', $hotelCode)->first();
        if (!$MasterHotel) {
            return response()->json([
                'status' => false,
                'message' => 'Hotel not found.',
            ], 404);
        }

        $HotelRooms = DB::table('hotel_rooms')->select('mmt_room_id as room_code', 'title','price','extra_bed_price','extra_bed_allowed')->where('hotel_id', $MasterHotel->id)->get();
        if ($HotelRooms->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No rooms found for the specified hotel.',
            ], 404);
        }
        unset($MasterHotel->id);
        $hotel = $MasterHotel;
        return response()->json([
            'status' => true,
            'hotel' => $hotel,
            'rooms' => $HotelRooms,
        ], 200);
    }

    public function getCancellationPolicy(Request $request){
        $service = 'hotel';
        if($request->has('service')){
            $service = strtolower($request->input('service'));
        }

        $cancellationPolicy = DB::table('cancel_policy')->where('service_type', $service)->where('vendor_id', 1)->get();

        if ($cancellationPolicy->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No cancellation policy found for the specified service.',
            ], 404);
        }

        foreach ($cancellationPolicy as $policy) {
            unset($policy->id);
            unset($policy->vendor_id);
            unset($policy->created_at);
            unset($policy->updated_at);
        }

        return response()->json([
            'status' => true,
            'service' => $service,
            'cancellation_policy' => $cancellationPolicy,
        ], 200);
    }

    /**
     * Fetch date-wise room inventory (total_available and initial_quantity) from today onwards
     * for a given YatraDham HotelCode and RoomCode.
     */
    public function getRoomInventory(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'HotelCode' => 'required|string',
            'RoomCode'  => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $hotelCode = trim($request->input('HotelCode'));
        $roomCode = trim($request->input('RoomCode'));

        try {
            $masterHotel = DB::table('master_hotels')
                ->select('id', 'name', 'yatra_hotel_id')
                ->where('yatra_hotel_id', $hotelCode)
                ->first();

            if (!$masterHotel) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Hotel not found for the provided HotelCode.',
                ], 404);
            }

            $hotelRoom = DB::table('hotel_rooms')
                ->select('id', 'title', 'yatra_room_id')
                ->where('yatra_room_id', $roomCode)
                ->where('hotel_id', $masterHotel->id)
                ->first();

            if (!$hotelRoom) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Room not found for the provided HotelCode and RoomCode.',
                ], 404);
            }

            $today = date('Y-m-d');
            $inventories = MasterInventory::select('date', 'total_available', 'initial_quantity')
                ->where('hotel_id', $masterHotel->id)
                ->where('room_id', $hotelRoom->id)
                ->where('date', '>=', $today)
                ->orderBy('date', 'asc')
                ->get();

            if ($inventories->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No inventory found from ' . $today . ' onwards for the specified hotel and room.',
                ], 404);
            }

            $data = $inventories->map(function ($item) {
                return [
                    'date'             => $item->date,
                    'total_available'  => (int) $item->total_available,
                    'initial_quantity' => (int) $item->initial_quantity,
                ];
            })->values();

            return response()->json([
                'status'    => true,
                'message'   => 'Room inventory fetched successfully.',
                'data'      => $data,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('YatraDham getRoomInventory failed', [
                'HotelCode' => $hotelCode,
                'RoomCode'  => $roomCode,
                'error'     => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Error occurred while fetching room inventory.',
            ], 500);
        }
    }

    /**
     * Fetch all YatraDham-mapped hotels with their hotel name and hotel code.
     */
    public function getHotels(Request $request)
    {
        try {
            $hotels = DB::table('master_hotels')
                ->select('name', 'yatra_hotel_id')
                ->whereNotNull('yatra_hotel_id')
                ->where('yatra_hotel_id', '!=', '')
                ->orderBy('name', 'asc')
                ->get();

            if ($hotels->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No hotels found.',
                ], 404);
            }

            $data = $hotels->map(function ($hotel) {
                return [
                    'hotel_name' => $hotel->name,
                    'hotel_code' => $hotel->yatra_hotel_id,
                ];
            })->values();

            return response()->json([
                'status'  => true,
                'message' => 'Hotels fetched successfully.',
                'data'    => $data,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Error occurred while fetching hotels.',
            ], 500);
        }
    }
}