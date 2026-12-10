<?php
include 'config.php';
require_once 'auth.php';   // sudah memanggil session_start()
require_page_access();     // cek login + hak akses menu

// Data dropdown filter: machine (dikelompokkan per plant) & kategori problem
$machine_by_plant = [];
$res_m = $conn->query("SELECT id, machine_name, plant FROM machine ORDER BY plant, id");
if ($res_m) {
    while ($m = $res_m->fetch_assoc()) {
        $machine_by_plant[$m['plant']][] = $m;
    }
}

$category_filter = [];
$res_c = $conn->query("SELECT id, name FROM problem_category ORDER BY sort_order, id");
if ($res_c) {
    while ($c = $res_c->fetch_assoc()) {
        $category_filter[] = $c;
    }
}
?>

<!DOCTYPE html>
<html>

<head>
    <title>History Stop Time</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

    <style>
        body {
            background: #f4f6f9;
            font-size: 14px;
        }

        .card {
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
        }

        /* TABLE */

        .table {
            font-size: 13px;
            white-space: nowrap;
            text-align: center;
        }

        .table th,
        .table td {
            vertical-align: middle;
            text-align: center;
        }

        .table thead th {
            background: #198754;
            color: white;
            font-weight: 600;
        }

        .table tbody tr:hover {
            background: #eef8f1;
        }

        .table-responsive {
            max-height: 650px;
            overflow: auto;
        }

        /* sticky header */

        .table-responsive thead th {
            position: sticky;
            top: 0;
            z-index: 20;
        }

        /* sticky plant & process column */

        .table th:nth-child(2),
        .table td:nth-child(2),
        .table th:nth-child(3),
        .table td:nth-child(3) {
            position: sticky;
            background: #fff;
            z-index: 15;
        }

        .table th:nth-child(2),
        .table td:nth-child(2) {
            left: 0;
            min-width: 100px;
            width: 100px;
        }

        .table th:nth-child(3),
        .table td:nth-child(3) {
            left: 100px;
            min-width: 160px;
        }

        .table thead th:nth-child(2),
        .table thead th:nth-child(3) {
            background: #198754;
            z-index: 25;
        }

        .machine-col {
            font-weight: 600;
            color: #0d6efd;
        }

        .text-limit {
            max-width: 220px;
            white-space: normal;
            overflow: hidden;
        }

        .duration-badge {
            background: #e8f5e9;
            color: #198754;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 12px;
        }

        .doc-btn {
            padding: 2px 6px;
            font-size: 11px;
        }

        .table th:nth-child(12),
        .table td:nth-child(12),
        .table th:nth-child(13),
        .table td:nth-child(13) {
            width: 90px;
        }

        .cat-badge {
            display: inline-block;
            max-width: 180px;
            white-space: normal;
            font-weight: 500;
            line-height: 1.3;
        }

        /* kotak filter ringkas */
        .filter-bar {
            padding: 8px 14px;
        }

        /* filter kolom di header tabel (gaya Excel) */
        .hf-btn {
            background: rgba(255, 255, 255, .22);
            border: 0;
            color: #fff;
            border-radius: 3px;
            font-size: 10px;
            line-height: 1;
            padding: 3px 5px;
            margin-left: 4px;
            cursor: pointer;
        }

        .hf-btn:hover {
            background: rgba(255, 255, 255, .4);
        }

        .hf-btn.active {
            background: #ffc107;
            color: #000;
        }

        #hfPanel {
            display: none;
            position: fixed;
            z-index: 3000;
            width: 250px;
            background: #fff;
            border: 1px solid #ced4da;
            border-radius: 8px;
            box-shadow: 0 6px 20px rgba(0, 0, 0, .2);
            font-size: 13px;
        }

        .hf-list {
            max-height: 280px;
            overflow-y: auto;
            padding: 4px 0;
        }

        .hf-item {
            padding: 5px 12px 5px 26px;
            cursor: pointer;
            position: relative;
            text-align: left;
        }

        .hf-item:hover {
            background: #eef8f1;
        }

        .hf-item.sel {
            font-weight: 600;
            color: #198754;
        }

        .hf-item.sel::before {
            content: "\2713";
            position: absolute;
            left: 8px;
        }

        .hf-group {
            padding: 4px 12px;
            font-size: 11px;
            font-weight: 700;
            color: #6c757d;
            text-transform: uppercase;
            background: #f8f9fa;
        }

        tfoot td {
            background: #e8f5e9;
            font-size: 14px;
            font-weight: 600;
        }
    </style>

</head>

<body>

    <!-- BAR USER: ← Monitoring (admin/superadmin) atau tab menu (user), nama + role + Logout -->
    <?php render_user_bar(); ?>

    <div class="container mt-4">

        <!-- HEADER -->

        <h3 class="text-center mb-4">
            History Stop Time
        </h3>


        <!-- EXPORT -->

        <div class="card shadow-sm p-4 mb-4">

            <div class="row">

                <div class="col-md-6">

                    <button class="btn btn-success w-100"
                        data-bs-toggle="modal"
                        data-bs-target="#exportDailyModal">

                        Export Daily Report

                    </button>

                </div>

                <div class="col-md-6">

                    <button class="btn btn-success w-100"
                        data-bs-toggle="modal"
                        data-bs-target="#exportMonthlyModal">

                        Export Monthly Report

                    </button>

                </div>

            </div>

        </div>


        <!-- FILTER (ringkas) -->

        <div class="card shadow-sm filter-bar mb-3">

            <div class="d-flex flex-wrap align-items-center gap-3">

                <span class="text-success fw-semibold small">Tampilkan data:</span>

                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="filterDate">Hari</label>
                    <input type="date"
                        id="filterDate"
                        class="form-control form-control-sm"
                        style="width:150px;"
                        value="<?= date('Y-m-d') ?>">
                </div>

                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="filterMonth">Bulan</label>
                    <input type="month"
                        id="filterMonth"
                        class="form-control form-control-sm"
                        style="width:150px;">
                </div>

                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="filterYear">Tahun</label>
                    <input type="number"
                        id="filterYear"
                        class="form-control form-control-sm"
                        style="width:90px;"
                        placeholder="2025"
                        min="2000"
                        max="2100">
                </div>

                <div class="ms-auto d-flex align-items-center gap-2">
                    <span id="hfSummary" class="small text-muted"></span>
                    <button type="button" id="resetFilter" class="btn btn-outline-secondary btn-sm py-0" style="display:none;">
                        Reset filter kolom
                    </button>
                </div>

            </div>

        </div>


        <!-- TABLE -->

        <div class="card shadow-sm p-4">

            <h5 class="mb-3">Data History Stop Time</h5>

            <div class="table-responsive">

                <table class="table table-bordered table-hover align-middle text-center">

                    <thead>

                        <tr>

                            <th>No</th>
                            <th>Plant <button type="button" class="hf-btn" data-filter="plant" title="Filter Plant">&#9662;</button></th>
                            <th>Process <button type="button" class="hf-btn" data-filter="machine" title="Filter Process">&#9662;</button></th>
                            <th>Machine Category <button type="button" class="hf-btn" data-filter="catMachine" title="Filter Machine Category">&#9662;</button></th>
                            <th>Machine Problem</th>
                            <th>Machine Action</th>
                            <th>Engine Type</th>
                            <th>Serial Number</th>
                            <th>Engine Category <button type="button" class="hf-btn" data-filter="catEngine" title="Filter Engine Category">&#9662;</button></th>
                            <th>Engine Problem</th>
                            <th>Engine Action</th>
                            <th>Documentation Machine</th>
                            <th>Documentation Engine</th>
                            <th>Handled By</th>
                            <th>Downtime Start</th>
                            <th>Downtime End</th>
                            <th>Maintenance Start</th>
                            <th>Maintenance End</th>
                            <th>Downtime Duration</th>
                            <th>Maintenance Duration</th>

                        </tr>

                    </thead>

                    <tbody id="maintenanceBody"></tbody>

                    <tfoot>

                        <tr>

                            <td colspan="18">
                                TOTAL
                            </td>

                            <td id="totalDowntime">
                                00:00:00
                            </td>

                            <td id="totalMaintenance">
                                00:00:00
                            </td>

                        </tr>

                    </tfoot>

                </table>

            </div>

        </div>

    </div>


    <!-- PANEL FILTER KOLOM (gaya Excel) -->

    <div id="hfPanel">
        <div class="p-2 border-bottom">
            <input type="text" id="hfSearch" class="form-control form-control-sm" placeholder="Cari...">
        </div>
        <div id="hfList" class="hf-list"></div>
    </div>


    <!-- MODAL IMAGE -->

    <div class="modal fade" id="imageModal">

        <div class="modal-dialog modal-lg modal-dialog-centered">

            <div class="modal-content">

                <div class="modal-header">

                    <h5 class="modal-title">
                        Documentation Preview
                    </h5>

                    <button class="btn-close" data-bs-dismiss="modal"></button>

                </div>

                <div class="modal-body text-center">

                    <img id="previewImage" src="" class="img-fluid">

                </div>

            </div>

        </div>

    </div>


    <!-- MODAL EXPORT DAILY -->

    <div class="modal fade" id="exportDailyModal">

        <div class="modal-dialog">

            <div class="modal-content">

                <div class="modal-header">

                    <h5 class="modal-title">
                        Export Daily Report
                    </h5>

                    <button class="btn-close" data-bs-dismiss="modal"></button>

                </div>

                <form method="GET" action="export_daily.php">

                    <div class="modal-body">

                        <label class="form-label">
                            Pilih Tanggal
                        </label>

                        <input type="date"
                            name="tanggal"
                            class="form-control"
                            required>

                    </div>

                    <div class="modal-footer">

                        <button type="button"
                            class="btn btn-secondary"
                            data-bs-dismiss="modal">

                            Batal

                        </button>

                        <button type="submit"
                            class="btn btn-success">

                            Export

                        </button>

                    </div>

                </form>

            </div>

        </div>

    </div>


    <!-- MODAL EXPORT MONTHLY -->

    <div class="modal fade" id="exportMonthlyModal">

        <div class="modal-dialog">

            <div class="modal-content">

                <div class="modal-header">

                    <h5 class="modal-title">
                        Export Monthly Report
                    </h5>

                    <button class="btn-close" data-bs-dismiss="modal"></button>

                </div>

                <form method="GET" action="export_monthly.php">

                    <div class="modal-body">

                        <label class="form-label">
                            Pilih Bulan
                        </label>

                        <input type="month"
                            name="bulan"
                            class="form-control"
                            required>

                    </div>

                    <div class="modal-footer">

                        <button type="button"
                            class="btn btn-secondary"
                            data-bs-dismiss="modal">

                            Batal

                        </button>

                        <button type="submit"
                            class="btn btn-success">

                            Export

                        </button>

                    </div>

                </form>

            </div>

        </div>

    </div>


    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        // Data pilihan filter kolom (dari database)
        const HF_DATA = <?= json_encode([
                            'plant'      => array_map(fn($p) => ['id' => (string)$p, 'label' => ucwords((string)$p)], array_keys($machine_by_plant)),
                            'machine'    => (function () use ($machine_by_plant) {
                                $rows = [];
                                foreach ($machine_by_plant as $plant => $ms) {
                                    foreach ($ms as $m) {
                                        $rows[] = ['id' => (string)$m['id'], 'label' => $m['machine_name'], 'plant' => (string)$plant, 'group' => ucwords((string)$plant)];
                                    }
                                }
                                return $rows;
                            })(),
                            'catMachine' => array_map(fn($c) => ['id' => (string)$c['id'], 'label' => $c['name']], $category_filter),
                            'catEngine'  => array_map(fn($c) => ['id' => (string)$c['id'], 'label' => $c['name']], $category_filter),
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const HF_NAME = {
            plant: "Plant",
            machine: "Process",
            catMachine: "Machine Category",
            catEngine: "Engine Category"
        };
        const hf = {
            plant: "",
            machine: "",
            catMachine: "",
            catEngine: ""
        };
        let hfKey = null;

        let currentFilterType = "daily";
        let currentFilterValue = $("#filterDate").val();

        function loadMaintenance(type, value) {

            $.ajax({

                url: "get_maintenance_data.php",
                type: "GET",

                data: {
                    filterType: type,
                    filterValue: value,
                    plant: hf.plant,
                    machineId: hf.machine,
                    catMachine: hf.catMachine,
                    catEngine: hf.catEngine
                },

                success: function(data) {

                    $("#maintenanceBody").html(data);

                }

            });

        }

        function refreshData() {

            if (currentFilterValue !== "")
                loadMaintenance(currentFilterType, currentFilterValue);

        }

        $(document).ready(function() {

            refreshData();

            setInterval(refreshData, 2000);

            $("#filterDate").on("change", function() {

                $("#filterMonth").val("");
                $("#filterYear").val("");

                currentFilterType = "daily";
                currentFilterValue = $(this).val();

                refreshData();

            });

            $("#filterMonth").on("change", function() {

                $("#filterDate").val("");
                $("#filterYear").val("");

                currentFilterType = "monthly";
                currentFilterValue = $(this).val();

                refreshData();

            });

            $("#filterYear").on("keyup change", function() {

                $("#filterDate").val("");
                $("#filterMonth").val("");

                if ($(this).val() !== "") {

                    currentFilterType = "yearly";
                    currentFilterValue = $(this).val();

                    refreshData();

                }

            });

            // Filter kolom gaya Excel (digabung dengan filter tanggal)
            function hfLabel(key) {
                const it = (HF_DATA[key] || []).find(o => o.id === hf[key]);
                return it ? it.label : "";
            }

            function hfRefreshUI() {
                let parts = [];
                $(".hf-btn").each(function() {
                    const k = $(this).data("filter");
                    $(this).toggleClass("active", hf[k] !== "");
                    if (hf[k] !== "") parts.push(HF_NAME[k] + ": " + hfLabel(k));
                });
                $("#hfSummary").text(parts.length ? "Filter: " + parts.join(" · ") : "");
                $("#resetFilter").toggle(parts.length > 0);
            }

            function hfClose() {
                $("#hfPanel").hide();
                hfKey = null;
            }

            function hfRender() {
                const q = $("#hfSearch").val().toLowerCase();
                const $list = $("#hfList").empty();
                const add = (cls, text, id) => $("<div>").addClass(cls).text(text).attr("data-id", id === undefined ? "" : id).appendTo($list);

                add("hf-item" + (hf[hfKey] === "" ? " sel" : ""), "(Semua)", "");

                let lastGroup = null;
                (HF_DATA[hfKey] || []).forEach(o => {
                    // Daftar Process hanya menampilkan plant yang dipilih
                    if (hfKey === "machine" && hf.plant !== "" && o.plant !== hf.plant) return;
                    if (q && o.label.toLowerCase().indexOf(q) === -1) return;
                    if (o.group !== undefined && o.group !== lastGroup) {
                        $("<div>").addClass("hf-group").text(o.group).appendTo($list);
                        lastGroup = o.group;
                    }
                    add("hf-item" + (hf[hfKey] === o.id ? " sel" : ""), o.label, o.id);
                });
            }

            $(document).on("click", ".hf-btn", function(e) {
                e.stopPropagation();
                const key = $(this).data("filter");
                if (hfKey === key && $("#hfPanel").is(":visible")) {
                    hfClose();
                    return;
                }
                hfKey = key;
                $("#hfSearch").val("");
                hfRender();
                const r = this.getBoundingClientRect();
                $("#hfPanel").css({
                    left: Math.max(8, Math.min(r.left, window.innerWidth - 262)),
                    top: r.bottom + 4
                }).show();
                $("#hfSearch").trigger("focus");
            });

            $("#hfSearch").on("input", hfRender);

            $("#hfList").on("click", ".hf-item", function() {
                hf[hfKey] = String($(this).attr("data-id"));
                // Ganti plant: kosongkan Process kalau Process terpilih bukan milik plant itu
                if (hfKey === "plant" && hf.machine !== "") {
                    const mch = HF_DATA.machine.find(o => o.id === hf.machine);
                    if (hf.plant !== "" && mch && mch.plant !== hf.plant) hf.machine = "";
                }
                hfClose();
                hfRefreshUI();
                refreshData();
            });

            $("#hfPanel").on("click", e => e.stopPropagation());
            $(document).on("click", hfClose);
            $(document).on("keydown", e => {
                if (e.key === "Escape") hfClose();
            });
            $(".table-responsive").on("scroll", hfClose);
            $(window).on("resize scroll", hfClose);

            $("#resetFilter").on("click", function() {
                hf.plant = hf.machine = hf.catMachine = hf.catEngine = "";
                hfRefreshUI();
                refreshData();
            });

            $(document).on("click", ".view-image", function() {

                let imagePath = $(this).data("image");

                $("#previewImage").attr("src", imagePath);

                new bootstrap.Modal(document.getElementById('imageModal')).show();

            });

        });
    </script>

</body>

</html>