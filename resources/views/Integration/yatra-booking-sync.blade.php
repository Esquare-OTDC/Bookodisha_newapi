@extends('layouts.app')

@section('title', 'Yatra Booking Synchronization')

@section('content')

<div class="container-fluid">
    <div class="row page-titles">
        <div class="col-md-12 align-self-center">
            <ol class="breadcrumb">
                <li class="breadcrumb-item">Home</li>
                <li class="breadcrumb-item">Hotel</li>
                <li class="breadcrumb-item active">Yatra Booking Synchronization</li>
            </ol>
        </div>
    </div>

    @if(Session::has('success'))
        <p class="flashMessage" style="color: #3bbc2e; text-align: center;">
            {{ Session::get('success') }}
            @php
                Session::forget('success');
            @endphp
        </p>
    @endif

    <div class="row">
        <div class="col-sm-12">
            <div class="white-box">
                <h3 class="box-title m-b-20">Synchronize Yatra Bookings</h3>

                <form id="yatraSyncForm" onsubmit="return false;">
                    @csrf
                    <div class="row">
                        <div class="col-md-4 form-group">
                            <label for="hotelCode">Hotel Name <span class="text-danger">*</span></label>
                            <select id="hotelCode" name="hotelCode" class="form-control" required>
                                <option value="">Select Hotel</option>
                                @foreach($MasterHotels as $hotel)
                                    <option value="{{ $hotel->yatra_hotel_id }}" data-id="{{ $hotel->id }}">
                                        {{ $hotel->name }} ({{ $hotel->yatra_hotel_id }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-2 form-group">
                            <label for="from_date">From Date <span class="text-danger">*</span></label>
                            <input type="date" id="from_date" name="from_date" class="form-control" value="{{ $fromDate }}" required>
                        </div>

                        <div class="col-md-2 form-group">
                            <label for="to_date">To Date <span class="text-danger">*</span></label>
                            <input type="date" id="to_date" name="to_date" class="form-control" value="{{ $toDate }}" required>
                        </div>

                        <div class="col-md-2 form-group">
                            <label for="data_type">Booking Type</label>
                            <select id="data_type" name="data_type" class="form-control" readonly style="pointer-events: none; background-color: #eeeeee;">
                                <option value="booking" selected>booking</option>
                            </select>
                        </div>

                        <div class="col-md-2 form-group" style="padding-top: 25px;">
                            <button type="submit" class="btn btn-primary btn-block" id="syncBtn">
                                <i class="fa fa-refresh"></i> Synchronize
                            </button>
                        </div>
                    </div>
                </form>

                <div id="syncAlert" class="alert m-t-15" style="display: none;"></div>

                <div id="syncResultSection" class="table-responsive m-t-20" style="display: none;">
                    <table class="display nowrap table table-hover table-bordered" id="syncResultTable">
                        <thead>
                            <tr>
                                <th>Booking ID</th>
                                <th>Guest Name</th>
                                <th>Room Type</th>
                                <th>Check In</th>
                                <th>Check Out</th>
                                <th>Price</th>
                                <th>Sync Status</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
    $(document).ready(function () {
        $('#yatraSyncForm').on('submit', function (e) {
            e.preventDefault();

            var hotelCode = $('#hotelCode').val();
            var fromDate = $('#from_date').val();
            var toDate = $('#to_date').val();
            var dataType = $('#data_type').val() || 'booking';

            if (!hotelCode || !fromDate || !toDate) {
                showAlert('danger', 'Please select a hotel, from date, and to date.');
                return;
            }

            if (toDate < fromDate) {
                showAlert('danger', 'To Date cannot be earlier than From Date.');
                return;
            }

            var $btn = $('#syncBtn');
            $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Synchronizing...');
            $('#syncAlert').hide();
            $('#syncResultSection').hide();
            $('#syncResultTable tbody').empty();

            $.ajax({
                type: 'POST',
                url: "{{ route('yatra-booking-sync-request') }}",
                headers: {
                    'X-CSRF-Token': '{{ csrf_token() }}'
                },
                data: {
                    hotelCode: hotelCode,
                    from_date: fromDate,
                    to_date: toDate,
                    data_type: dataType
                },
                success: function (response) {
                    if (response.status == 1) {
                        showAlert('success', response.message);
                        if (response.data && response.data.length > 0) {
                            var rowsHtml = '';
                            $.each(response.data, function (idx, row) {
                                rowsHtml += '<tr>' +
                                    '<td>' + escapeHtml(row.order_id) + '</td>' +
                                    '<td>' + escapeHtml(row.guest_name) + '</td>' +
                                    '<td>' + escapeHtml(row.room_type) + '</td>' +
                                    '<td>' + escapeHtml(row.check_in) + '</td>' +
                                    '<td>' + escapeHtml(row.check_out) + '</td>' +
                                    '<td>' + escapeHtml(row.price) + '</td>' +
                                    '<td>' + escapeHtml(row.sync_status) + '</td>' +
                                    '</tr>';
                            });
                            $('#syncResultTable tbody').html(rowsHtml);
                            $('#syncResultSection').show();
                        }
                    } else {
                        showAlert('danger', response.message || 'Synchronization failed.');
                    }
                },
                error: function (xhr) {
                    var msg = 'An unexpected error occurred while synchronizing bookings.';
                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        msg = xhr.responseJSON.message;
                    }
                    showAlert('danger', msg);
                },
                complete: function () {
                    $btn.prop('disabled', false).html('<i class="fa fa-refresh"></i> Synchronize');
                }
            });
        });

        function showAlert(type, message) {
            $('#syncAlert')
                .removeClass('alert-success alert-danger')
                .addClass('alert-' + type)
                .text(message)
                .show();
        }

        function escapeHtml(text) {
            if (text === null || text === undefined) {
                return '';
            }
            return $('<div>').text(String(text)).html();
        }
    });
</script>

@endsection
