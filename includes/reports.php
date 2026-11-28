<?php
// includes/reports.php - Report Generation Functions
// All report generation functions for CSV and PDF exports

// Function to generate CSV report with NEW format (dates as columns) including debt for period and net earnings
function generateCSVReport($start_date, $end_date, $conn, $include_earnings = false, $route_id = null)
{
    // Clear any previous output
    if (ob_get_level()) {
        ob_end_clean();
    }

    // Get all dates in the range
    $dates = [];
    $current = strtotime($start_date);
    $end = strtotime($end_date);
    while ($current <= $end) {
        $dates[] = date('Y-m-d', $current);
        $current = strtotime('+1 day', $current);
    }

    // Build query to get farmers and their daily collections
    $report_sql = "SELECT 
                    f.id,
                    f.farmer_id,
                    f.name as farmer_name,
                    f.route_id,
                    r.name as route_name,
                    f.phone
                  FROM farmers f
                  LEFT JOIN routes r ON f.route_id = r.id";

    $params = [];
    $types = "";

    // Add route filter if specified
    if ($route_id) {
        $report_sql .= " WHERE f.route_id = ?";
        $params[] = $route_id;
        $types .= "i";
    }

    $report_sql .= " ORDER BY r.name, f.name";

    $stmt = $conn->prepare($report_sql);
    if (!$stmt) {
        error_log("SQL Error: " . $conn->error);
        return;
    }

    if ($route_id) {
        $stmt->bind_param($types, $route_id);
    }

    $stmt->execute();
    $farmers_result = $stmt->get_result();

    // Get route name for filename
    $route_name = "";
    if ($route_id) {
        $route_sql = "SELECT name FROM routes WHERE id = ?";
        $route_stmt = $conn->prepare($route_sql);
        $route_stmt->bind_param("i", $route_id);
        $route_stmt->execute();
        $route_result = $route_stmt->get_result();
        if ($route_row = $route_result->fetch_assoc()) {
            $route_name = "_" . preg_replace('/[^a-zA-Z0-9]/', '_', $route_row['name']);
        }
        $route_stmt->close();
    }

    // Force download for both mobile and desktop
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="milk_report_' . $start_date . '_to_' . $end_date . $route_name . '.csv"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    // Open output stream
    $output = fopen('php://output', 'w');

    // Add BOM for UTF-8 compatibility with Excel
    fputs($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

    // CSV headers - include debt for period and net payable columns
    $headers = [];
    if (!$route_id) {
        $headers[] = 'Farmer ID';
    }
    $headers[] = 'Farmer Name';

    // Add date columns
    foreach ($dates as $date) {
        $headers[] = date('j', strtotime($date));
    }

    $headers[] = 'Rate (KES/L)';
    $headers[] = 'Total (L)';
    $headers[] = 'Total Earnings (KES)';
    $headers[] = 'Debt In Period (KES)';
    $headers[] = 'Net Payable (KES)';

    if (!$route_id) {
        array_splice($headers, count($dates) + 2, 0, ['Route']);
    }

    fputcsv($output, $headers);

    // Process farmers and their collections
    $total_milk_all = 0;
    $total_earnings_all = 0;
    $total_debt_all = 0;
    $total_net_all = 0;
    $total_farmers = 0;

    while ($farmer = $farmers_result->fetch_assoc()) {
        // Get milk collections for this farmer in the date range
        $collections_sql = "SELECT collection_date, qty FROM milk_collections 
                            WHERE farmer_id = ? 
                            AND collection_date BETWEEN ? AND ?";
        $collections_stmt = $conn->prepare($collections_sql);
        if (!$collections_stmt) {
            continue;
        }

        $collections_stmt->bind_param("iss", $farmer['id'], $start_date, $end_date);
        $collections_stmt->execute();
        $collections_result = $collections_stmt->get_result();

        // Initialize quantities array for all dates
        $quantities = array_fill_keys($dates, 0);
        $total_qty = 0;
        $total_earnings = 0;

        // Fill in actual quantities
        while ($collection = $collections_result->fetch_assoc()) {
            $collection_date = $collection['collection_date'];
            if (isset($quantities[$collection_date])) {
                $quantities[$collection_date] = (float)$collection['qty'];
                $total_qty += (float)$collection['qty'];

                // Calculate earnings for this day
                if ($include_earnings) {
                    $price = getMilkPrice($conn, $farmer['route_id'], $collection_date);
                    $total_earnings += (float)$collection['qty'] * $price;
                }
            }
        }
        $collections_stmt->close();

        // Skip farmers with no collections in the period
        if ($total_qty == 0) {
            continue;
        }

        // Calculate average rate
        $average_rate = ($total_qty > 0 && $include_earnings) ? ($total_earnings / $total_qty) : 0;

        // Get debt incurred within the report period (not total balance)
        $debt_in_period = getFarmerDebtInRange($conn, $farmer['id'], $start_date, $end_date);
        $net_payable = $total_earnings - $debt_in_period;

        // Build data row
        $data_row = [];
        if (!$route_id) {
            $data_row[] = $farmer['farmer_id'];
        }
        $data_row[] = $farmer['farmer_name'];

        // Add quantities for each date
        foreach ($dates as $date) {
            $data_row[] = number_format($quantities[$date], 2);
        }

        if (!$route_id) {
            $data_row[] = $farmer['route_name'];
        }

        $data_row[] = number_format($average_rate, 2);
        $data_row[] = number_format($total_qty, 2);
        $data_row[] = number_format($total_earnings, 2);
        $data_row[] = number_format($debt_in_period, 2);
        $data_row[] = number_format($net_payable, 2);

        fputcsv($output, $data_row);

        // Update totals
        $total_milk_all += $total_qty;
        $total_earnings_all += $total_earnings;
        $total_debt_all += $debt_in_period;
        $total_net_all += $net_payable;
        $total_farmers++;
    }

    $stmt->close();

    // Add summary section
    fputcsv($output, []);
    fputcsv($output, ['REPORT SUMMARY', '', '', '', '', '']);
    fputcsv($output, ['Period:', $start_date . ' to ' . $end_date, '', '', '', '', '']);
    fputcsv($output, ['Total Days:', count($dates) . ' days', '', '', '', '', '']);
    if ($route_id) {
        fputcsv($output, ['Route Filter:', $route_name ? str_replace('_', ' ', substr($route_name, 1)) : 'Selected Route', '', '', '', '', '']);
    }
    fputcsv($output, ['Total Farmers with Collections:', $total_farmers, '', '', '', '', '']);
    fputcsv($output, ['Total Milk Collected (L):', number_format($total_milk_all, 2), '', '', '', '', '']);

    if ($include_earnings) {
        fputcsv($output, ['Total Farmer Earnings (KES):', number_format($total_earnings_all, 2), '', '', '', '', '']);
        fputcsv($output, ['Total Debt In Period (KES):', number_format($total_debt_all, 2), '', '', '', '', '']);
        fputcsv($output, ['Total Net Payable (KES):', number_format($total_net_all, 2), '', '', '', '', '']);
    }

    fputcsv($output, ['Generated Date:', date('Y-m-d H:i:s'), '', '', '', '', '']);

    fclose($output);
    exit();
}

// Function to generate PDF report with debt for period and net earnings
function generatePDFReport($start_date, $end_date, $conn, $include_earnings = false, $route_id = null)
{
    // Clear any previous output
    if (ob_get_level()) {
        ob_end_clean();
    }

    try {
        // Check for PDF libraries
        $fpdf_path = __DIR__ . '/../fpdf/fpdf.php';
        $fpdf_exists = file_exists($fpdf_path);

        if (!$fpdf_exists) {
            $fpdf_path = __DIR__ . '/../fpdf.php';
            $fpdf_exists = file_exists($fpdf_path);

            if (!$fpdf_exists) {
                $tcpdf_path = __DIR__ . '/../tcpdf/tcpdf.php';
                if (file_exists($tcpdf_path)) {
                    require_once($tcpdf_path);
                    $use_tcpdf = true;
                } else {
                    // Fallback to CSV if no PDF library found
                    $_SESSION['message'] = "PDF library not found. Using CSV format instead.";
                    $_SESSION['message_type'] = "warning";
                    generateCSVReport($start_date, $end_date, $conn, $include_earnings, $route_id);
                    return;
                }
            }
        }

        if (!isset($use_tcpdf)) {
            require_once($fpdf_path);
        }

        // Get all dates in the range
        $dates = [];
        $current = strtotime($start_date);
        $end = strtotime($end_date);
        while ($current <= $end) {
            $dates[] = date('Y-m-d', $current);
            $current = strtotime('+1 day', $current);
        }

        // Get farmers data (without total debt, we'll compute period debt separately)
        $report_sql = "SELECT 
                        f.id,
                        f.farmer_id,
                        f.name as farmer_name,
                        f.route_id,
                        r.name as route_name,
                        f.phone
                      FROM farmers f
                      LEFT JOIN routes r ON f.route_id = r.id";

        $params = [];
        $types = "";

        if ($route_id) {
            $report_sql .= " WHERE f.route_id = ?";
            $params[] = $route_id;
            $types .= "i";
        }

        $report_sql .= " ORDER BY r.name, f.name";

        $stmt = $conn->prepare($report_sql);
        if (!$stmt) {
            error_log("SQL Error: " . $conn->error);
            generateCSVReport($start_date, $end_date, $conn, $include_earnings, $route_id);
            return;
        }

        if ($route_id) {
            $stmt->bind_param($types, $route_id);
        }

        $stmt->execute();
        $farmers_result = $stmt->get_result();

        // Get route name for title
        $route_name = "";
        if ($route_id) {
            $route_sql = "SELECT name FROM routes WHERE id = ?";
            $route_stmt = $conn->prepare($route_sql);
            $route_stmt->bind_param("i", $route_id);
            $route_stmt->execute();
            $route_result = $route_stmt->get_result();
            if ($route_row = $route_result->fetch_assoc()) {
                $route_name = " - " . $route_row['name'] . " Route";
            }
            $route_stmt->close();
        }

        // Process farmers and their collections
        $farmers_data = [];
        $total_milk_all = 0;
        $total_earnings_all = 0;
        $total_debt_all = 0;
        $total_net_all = 0;
        $total_farmers = 0;

        while ($farmer = $farmers_result->fetch_assoc()) {
            // Get milk collections for this farmer in the date range
            $collections_sql = "SELECT collection_date, qty FROM milk_collections 
                                WHERE farmer_id = ? 
                                AND collection_date BETWEEN ? AND ?";
            $collections_stmt = $conn->prepare($collections_sql);
            if (!$collections_stmt) {
                continue;
            }

            $collections_stmt->bind_param("iss", $farmer['id'], $start_date, $end_date);
            $collections_stmt->execute();
            $collections_result = $collections_stmt->get_result();

            // Initialize quantities array for all dates
            $quantities = array_fill_keys($dates, 0);
            $total_qty = 0;
            $total_earnings = 0;

            // Fill in actual quantities
            while ($collection = $collections_result->fetch_assoc()) {
                $collection_date = $collection['collection_date'];
                if (isset($quantities[$collection_date])) {
                    $quantities[$collection_date] = (float)$collection['qty'];
                    $total_qty += (float)$collection['qty'];

                    // Calculate earnings for this day
                    if ($include_earnings) {
                        $price = getMilkPrice($conn, $farmer['route_id'], $collection_date);
                        $total_earnings += (float)$collection['qty'] * $price;
                    }
                }
            }
            $collections_stmt->close();

            // Skip farmers with no collections in the period
            if ($total_qty == 0) {
                continue;
            }

            // Calculate average rate
            $average_rate = ($total_qty > 0 && $include_earnings) ? ($total_earnings / $total_qty) : 0;
            $debt_in_period = getFarmerDebtInRange($conn, $farmer['id'], $start_date, $end_date);
            $net_payable = $total_earnings - $debt_in_period;

            $farmers_data[] = [
                'farmer_id' => $farmer['farmer_id'],
                'name' => $farmer['farmer_name'],
                'route_name' => $farmer['route_name'],
                'quantities' => $quantities,
                'total_qty' => $total_qty,
                'average_rate' => $average_rate,
                'total_earnings' => $total_earnings,
                'debt_in_period' => $debt_in_period,
                'net_payable' => $net_payable
            ];

            // Update totals
            $total_milk_all += $total_qty;
            $total_earnings_all += $total_earnings;
            $total_debt_all += $debt_in_period;
            $total_net_all += $net_payable;
            $total_farmers++;
        }

        $stmt->close();

        if (isset($use_tcpdf) && $use_tcpdf) {
            // Using TCPDF
            $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
            $pdf->SetCreator('Milk Collection System');
            $pdf->SetAuthor('Admin');
            $pdf->SetTitle('Milk Collection Report - ' . $start_date . ' to ' . $end_date);
            $pdf->SetSubject('Milk Collection Report');
            $pdf->SetKeywords('Milk, Collection, Report');

            $pdf->SetDefaultMonospacedFont(PDF_FONT_MONOSPACED);
            $pdf->SetMargins(10, 10, 10);
            $pdf->SetHeaderMargin(5);
            $pdf->SetFooterMargin(10);
            $pdf->setPrintHeader(false);
            $pdf->setPrintFooter(false);
            $pdf->SetAutoPageBreak(TRUE, 15);
            $pdf->AddPage();

            // Title
            $pdf->SetFont('helvetica', 'B', 16);
            $pdf->Cell(0, 10, 'Milk Collection Report' . $route_name, 0, 1, 'C');
            $pdf->SetFont('helvetica', 'B', 12);
            $pdf->Cell(0, 10, date('F j, Y', strtotime($start_date)) . ' to ' . date('F j, Y', strtotime($end_date)), 0, 1, 'C');
            $pdf->Ln(5);

            // Calculate column widths
            $num_dates = count($dates);
            $page_width = 280;
            $date_col_width = min(10, ($page_width - 80) / ($num_dates + 6));

            // Table header
            $pdf->SetFont('helvetica', 'B', 7);
            $pdf->SetFillColor(200, 220, 255);

            if (!$route_id) {
                $pdf->Cell(20, 7, 'Farmer ID', 1, 0, 'C', true);
            }
            $pdf->Cell(35, 7, 'Farmer Name', 1, 0, 'C', true);

            foreach ($dates as $date) {
                $pdf->Cell($date_col_width, 7, date('j', strtotime($date)), 1, 0, 'C', true);
            }

            if (!$route_id) {
                $pdf->Cell(18, 7, 'Route', 1, 0, 'C', true);
            }
            $pdf->Cell(12, 7, 'Rate', 1, 0, 'C', true);
            $pdf->Cell(12, 7, 'Total', 1, 0, 'C', true);
            $pdf->Cell(18, 7, 'Earnings', 1, 0, 'C', true);
            $pdf->Cell(18, 7, 'Debt (Period)', 1, 0, 'C', true);
            $pdf->Cell(18, 7, 'Net Payable', 1, 1, 'C', true);

            // Table data
            $pdf->SetFont('helvetica', '', 6);

            foreach ($farmers_data as $farmer) {
                if (!$route_id) {
                    $pdf->Cell(20, 5, $farmer['farmer_id'], 1, 0, 'C');
                }
                $pdf->Cell(35, 5, substr($farmer['name'], 0, 18), 1, 0, 'L');

                foreach ($dates as $date) {
                    $qty = $farmer['quantities'][$date];
                    $pdf->Cell($date_col_width, 5, $qty > 0 ? number_format($qty, 1) : '-', 1, 0, 'C');
                }

                if (!$route_id) {
                    $pdf->Cell(18, 5, substr($farmer['route_name'], 0, 8), 1, 0, 'C');
                }
                $pdf->Cell(12, 5, $include_earnings ? number_format($farmer['average_rate'], 0) : '-', 1, 0, 'R');
                $pdf->Cell(12, 5, number_format($farmer['total_qty'], 1), 1, 0, 'R');
                $pdf->Cell(18, 5, $include_earnings ? number_format($farmer['total_earnings'], 0) : '-', 1, 0, 'R');
                $pdf->Cell(18, 5, number_format($farmer['debt_in_period'], 0), 1, 0, 'R');
                $pdf->Cell(18, 5, number_format($farmer['net_payable'], 0), 1, 1, 'R');

                if ($pdf->GetY() > 180) {
                    $pdf->AddPage();
                    $pdf->SetFont('helvetica', 'B', 7);
                    $pdf->SetFillColor(200, 220, 255);
                    if (!$route_id) {
                        $pdf->Cell(20, 7, 'Farmer ID', 1, 0, 'C', true);
                    }
                    $pdf->Cell(35, 7, 'Farmer Name', 1, 0, 'C', true);
                    foreach ($dates as $date) {
                        $pdf->Cell($date_col_width, 7, date('j', strtotime($date)), 1, 0, 'C', true);
                    }
                    if (!$route_id) {
                        $pdf->Cell(18, 7, 'Route', 1, 0, 'C', true);
                    }
                    $pdf->Cell(12, 7, 'Rate', 1, 0, 'C', true);
                    $pdf->Cell(12, 7, 'Total', 1, 0, 'C', true);
                    $pdf->Cell(18, 7, 'Earnings', 1, 0, 'C', true);
                    $pdf->Cell(18, 7, 'Debt (Period)', 1, 0, 'C', true);
                    $pdf->Cell(18, 7, 'Net Payable', 1, 1, 'C', true);
                    $pdf->SetFont('helvetica', '', 6);
                }
            }

            // Summary
            $pdf->Ln(8);
            $pdf->SetFont('helvetica', 'B', 12);
            $pdf->Cell(0, 8, 'Report Summary', 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 9);

            $summary = array(
                'Total Farmers with Collections:' => $total_farmers,
                'Total Milk Collected:' => number_format($total_milk_all, 2) . ' Liters',
                'Report Period Days:' => count($dates) . ' days',
                'Date Range:' => date('M j, Y', strtotime($start_date)) . ' to ' . date('M j, Y', strtotime($end_date))
            );

            if ($include_earnings) {
                $summary['Total Farmer Earnings:'] = 'KES ' . number_format($total_earnings_all, 2);
                $summary['Total Debt In Period:'] = 'KES ' . number_format($total_debt_all, 2);
                $summary['Total Net Payable:'] = 'KES ' . number_format($total_net_all, 2);
            }

            if ($route_id) {
                $summary['Route Filter:'] = $route_name;
            }

            $summary['Generated:'] = date('Y-m-d H:i:s');

            foreach ($summary as $key => $value) {
                $pdf->Cell(60, 6, $key, 0, 0, 'L');
                $pdf->Cell(0, 6, $value, 0, 1, 'L');
            }
        } else {
            // Using FPDF
            $pdf = new FPDF('L', 'mm', 'A4');
            $pdf->AddPage();

            $pdf->SetFont('Arial', 'B', 16);
            $pdf->Cell(0, 10, 'Milk Collection Report' . $route_name, 0, 1, 'C');
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->Cell(0, 10, date('F j, Y', strtotime($start_date)) . ' to ' . date('F j, Y', strtotime($end_date)), 0, 1, 'C');
            $pdf->Ln(5);

            $num_dates = count($dates);
            $page_width = 280;
            $date_col_width = min(10, ($page_width - 80) / ($num_dates + 6));

            $pdf->SetFont('Arial', 'B', 7);
            $pdf->SetFillColor(200, 220, 255);

            if (!$route_id) {
                $pdf->Cell(20, 7, 'Farmer ID', 1, 0, 'C', true);
            }
            $pdf->Cell(35, 7, 'Farmer Name', 1, 0, 'C', true);

            foreach ($dates as $date) {
                $pdf->Cell($date_col_width, 7, date('j', strtotime($date)), 1, 0, 'C', true);
            }

            if (!$route_id) {
                $pdf->Cell(18, 7, 'Route', 1, 0, 'C', true);
            }
            $pdf->Cell(12, 7, 'Rate', 1, 0, 'C', true);
            $pdf->Cell(12, 7, 'Total', 1, 0, 'C', true);
            $pdf->Cell(18, 7, 'Earnings', 1, 0, 'C', true);
            $pdf->Cell(18, 7, 'Debt (Period)', 1, 0, 'C', true);
            $pdf->Cell(18, 7, 'Net Payable', 1, 1, 'C', true);

            $pdf->SetFont('Arial', '', 6);

            foreach ($farmers_data as $farmer) {
                if (!$route_id) {
                    $pdf->Cell(20, 5, $farmer['farmer_id'], 1, 0, 'C');
                }
                $pdf->Cell(35, 5, substr($farmer['name'], 0, 18), 1, 0, 'L');

                foreach ($dates as $date) {
                    $qty = $farmer['quantities'][$date];
                    $pdf->Cell($date_col_width, 5, $qty > 0 ? number_format($qty, 1) : '-', 1, 0, 'C');
                }

                if (!$route_id) {
                    $pdf->Cell(18, 5, substr($farmer['route_name'], 0, 8), 1, 0, 'C');
                }
                $pdf->Cell(12, 5, $include_earnings ? number_format($farmer['average_rate'], 0) : '-', 1, 0, 'R');
                $pdf->Cell(12, 5, number_format($farmer['total_qty'], 1), 1, 0, 'R');
                $pdf->Cell(18, 5, $include_earnings ? number_format($farmer['total_earnings'], 0) : '-', 1, 0, 'R');
                $pdf->Cell(18, 5, number_format($farmer['debt_in_period'], 0), 1, 0, 'R');
                $pdf->Cell(18, 5, number_format($farmer['net_payable'], 0), 1, 1, 'R');

                if ($pdf->GetY() > 180) {
                    $pdf->AddPage();
                    $pdf->SetFont('Arial', 'B', 7);
                    $pdf->SetFillColor(200, 220, 255);
                    if (!$route_id) {
                        $pdf->Cell(20, 7, 'Farmer ID', 1, 0, 'C', true);
                    }
                    $pdf->Cell(35, 7, 'Farmer Name', 1, 0, 'C', true);
                    foreach ($dates as $date) {
                        $pdf->Cell($date_col_width, 7, date('j', strtotime($date)), 1, 0, 'C', true);
                    }
                    if (!$route_id) {
                        $pdf->Cell(18, 7, 'Route', 1, 0, 'C', true);
                    }
                    $pdf->Cell(12, 7, 'Rate', 1, 0, 'C', true);
                    $pdf->Cell(12, 7, 'Total', 1, 0, 'C', true);
                    $pdf->Cell(18, 7, 'Earnings', 1, 0, 'C', true);
                    $pdf->Cell(18, 7, 'Debt (Period)', 1, 0, 'C', true);
                    $pdf->Cell(18, 7, 'Net Payable', 1, 1, 'C', true);
                    $pdf->SetFont('Arial', '', 6);
                }
            }

            $pdf->Ln(8);
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->Cell(0, 8, 'Report Summary', 0, 1, 'L');
            $pdf->SetFont('Arial', '', 9);

            $pdf->Cell(60, 6, 'Total Farmers with Collections:', 0, 0, 'L');
            $pdf->Cell(0, 6, $total_farmers, 0, 1, 'L');

            $pdf->Cell(60, 6, 'Total Milk Collected:', 0, 0, 'L');
            $pdf->Cell(0, 6, number_format($total_milk_all, 2) . ' Liters', 0, 1, 'L');

            $pdf->Cell(60, 6, 'Report Period Days:', 0, 0, 'L');
            $pdf->Cell(0, 6, count($dates) . ' days', 0, 1, 'L');

            $pdf->Cell(60, 6, 'Date Range:', 0, 0, 'L');
            $pdf->Cell(0, 6, date('M j, Y', strtotime($start_date)) . ' to ' . date('M j, Y', strtotime($end_date)), 0, 1, 'L');

            if ($include_earnings) {
                $pdf->Cell(60, 6, 'Total Farmer Earnings:', 0, 0, 'L');
                $pdf->Cell(0, 6, 'KES ' . number_format($total_earnings_all, 2), 0, 1, 'L');
                $pdf->Cell(60, 6, 'Total Debt In Period:', 0, 0, 'L');
                $pdf->Cell(0, 6, 'KES ' . number_format($total_debt_all, 2), 0, 1, 'L');
                $pdf->Cell(60, 6, 'Total Net Payable:', 0, 0, 'L');
                $pdf->Cell(0, 6, 'KES ' . number_format($total_net_all, 2), 0, 1, 'L');
            }

            if ($route_id) {
                $pdf->Cell(60, 6, 'Route Filter:', 0, 0, 'L');
                $pdf->Cell(0, 6, $route_name, 0, 1, 'L');
            }

            $pdf->Cell(60, 6, 'Generated:', 0, 0, 'L');
            $pdf->Cell(0, 6, date('Y-m-d H:i:s'), 0, 1, 'L');
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        $route_filename = "";
        if ($route_id) {
            $route_name_safe = preg_replace('/[^a-zA-Z0-9]/', '_', $route_name);
            $route_filename = $route_name_safe . '_';
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="milk_report_' . $route_filename . $start_date . '_to_' . $end_date . '.pdf"');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        $pdf->Output('D', 'milk_report_' . $route_filename . $start_date . '_to_' . $end_date . '.pdf');
    } catch (Exception $e) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        error_log("PDF Generation Error: " . $e->getMessage());
        $_SESSION['message'] = "PDF generation failed. Using CSV format instead.";
        $_SESSION['message_type'] = "error";
        generateCSVReport($start_date, $end_date, $conn, $include_earnings, $route_id);
    }
    exit();
}

// Generate Sales CSV Report (with farmer earnings and revenue per day)
function generateSalesCSVReport($start_date, $end_date, $conn)
{
    if (ob_get_level()) {
        ob_end_clean();
    }

    // Fetch sales data for the date range
    $sql = "SELECT sale_date, qty, sale_price_per_liter 
            FROM sales 
            WHERE sale_date BETWEEN ? AND ?
            ORDER BY sale_date";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("SQL Error: " . $conn->error);
        return;
    }
    $stmt->bind_param("ss", $start_date, $end_date);
    $stmt->execute();
    $result = $stmt->get_result();

    $sales = [];
    $total_qty = 0;
    $total_amount = 0;
    $total_farmer_earnings = 0;
    $total_revenue = 0;
    while ($row = $result->fetch_assoc()) {
        $farmer_earnings = getFarmerEarningsByDate($conn, $row['sale_date']);
        $sale_amount = $row['qty'] * $row['sale_price_per_liter'];
        $revenue = $sale_amount - $farmer_earnings;

        $row['farmer_earnings'] = $farmer_earnings;
        $row['sale_amount'] = $sale_amount;
        $row['revenue'] = $revenue;
        $sales[] = $row;

        $total_qty += $row['qty'];
        $total_amount += $sale_amount;
        $total_farmer_earnings += $farmer_earnings;
        $total_revenue += $revenue;
    }
    $stmt->close();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sales_report_' . $start_date . '_to_' . $end_date . '.csv"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fputs($output, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM

    // Headers (now include Farmer Earnings and Revenue)
    fputcsv($output, ['Date', 'Quantity (L)', 'Price/L (KES)', 'Total Sale (KES)', 'Farmer Earnings (KES)', 'Revenue (KES)']);

    foreach ($sales as $sale) {
        fputcsv($output, [
            $sale['sale_date'],
            number_format($sale['qty'], 2),
            number_format($sale['sale_price_per_liter'], 2),
            number_format($sale['sale_amount'], 2),
            number_format($sale['farmer_earnings'], 2),
            number_format($sale['revenue'], 2)
        ]);
    }

    // Summary
    fputcsv($output, []);
    fputcsv($output, ['REPORT SUMMARY', '', '', '', '', '']);
    fputcsv($output, ['Period:', $start_date . ' to ' . $end_date, '', '', '', '']);
    fputcsv($output, ['Total Quantity (L):', number_format($total_qty, 2), '', '', '', '']);
    fputcsv($output, ['Total Sales Amount (KES):', number_format($total_amount, 2), '', '', '', '']);
    fputcsv($output, ['Total Farmer Earnings (KES):', number_format($total_farmer_earnings, 2), '', '', '', '']);
    fputcsv($output, ['Total Revenue (KES):', number_format($total_revenue, 2), '', '', '', '']);
    fputcsv($output, ['Generated Date:', date('Y-m-d H:i:s'), '', '', '', '']);

    fclose($output);
    exit();
}

// Generate Sales PDF Report (with farmer earnings and revenue per day)
function generateSalesPDFReport($start_date, $end_date, $conn)
{
    if (ob_get_level()) {
        ob_end_clean();
    }

    try {
        // Check for PDF libraries (same as in generatePDFReport)
        $fpdf_path = __DIR__ . '/../fpdf/fpdf.php';
        $fpdf_exists = file_exists($fpdf_path);

        if (!$fpdf_exists) {
            $fpdf_path = __DIR__ . '/../fpdf.php';
            $fpdf_exists = file_exists($fpdf_path);

            if (!$fpdf_exists) {
                $tcpdf_path = __DIR__ . '/../tcpdf/tcpdf.php';
                if (file_exists($tcpdf_path)) {
                    require_once($tcpdf_path);
                    $use_tcpdf = true;
                } else {
                    $_SESSION['message'] = "PDF library not found. Using CSV format instead.";
                    $_SESSION['message_type'] = "warning";
                    generateSalesCSVReport($start_date, $end_date, $conn);
                    return;
                }
            }
        }

        if (!isset($use_tcpdf)) {
            require_once($fpdf_path);
        }

        // Fetch sales data
        $sql = "SELECT sale_date, qty, sale_price_per_liter 
                FROM sales 
                WHERE sale_date BETWEEN ? AND ?
                ORDER BY sale_date";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log("SQL Error: " . $conn->error);
            generateSalesCSVReport($start_date, $end_date, $conn);
            return;
        }
        $stmt->bind_param("ss", $start_date, $end_date);
        $stmt->execute();
        $result = $stmt->get_result();

        $sales = [];
        $total_qty = 0;
        $total_amount = 0;
        $total_farmer_earnings = 0;
        $total_revenue = 0;
        while ($row = $result->fetch_assoc()) {
            $farmer_earnings = getFarmerEarningsByDate($conn, $row['sale_date']);
            $sale_amount = $row['qty'] * $row['sale_price_per_liter'];
            $revenue = $sale_amount - $farmer_earnings;

            $row['farmer_earnings'] = $farmer_earnings;
            $row['sale_amount'] = $sale_amount;
            $row['revenue'] = $revenue;
            $sales[] = $row;

            $total_qty += $row['qty'];
            $total_amount += $sale_amount;
            $total_farmer_earnings += $farmer_earnings;
            $total_revenue += $revenue;
        }
        $stmt->close();

        if (isset($use_tcpdf) && $use_tcpdf) {
            // TCPDF
            $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
            $pdf->SetCreator('Milk Collection System');
            $pdf->SetAuthor('Admin');
            $pdf->SetTitle('Sales Report - ' . $start_date . ' to ' . $end_date);
            $pdf->SetSubject('Sales Report');

            $pdf->SetDefaultMonospacedFont(PDF_FONT_MONOSPACED);
            $pdf->SetMargins(10, 10, 10);
            $pdf->SetAutoPageBreak(TRUE, 15);
            $pdf->AddPage();

            $pdf->SetFont('helvetica', 'B', 16);
            $pdf->Cell(0, 10, 'Sales Report', 0, 1, 'C');
            $pdf->SetFont('helvetica', 'B', 12);
            $pdf->Cell(0, 10, date('F j, Y', strtotime($start_date)) . ' to ' . date('F j, Y', strtotime($end_date)), 0, 1, 'C');
            $pdf->Ln(5);

            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->SetFillColor(200, 220, 255);
            // Columns: Date, Quantity, Price/L, Total Sale, Farmer Earnings, Revenue
            $pdf->Cell(30, 8, 'Date', 1, 0, 'C', true);
            $pdf->Cell(30, 8, 'Quantity (L)', 1, 0, 'C', true);
            $pdf->Cell(30, 8, 'Price/L (KES)', 1, 0, 'C', true);
            $pdf->Cell(30, 8, 'Total Sale (KES)', 1, 0, 'C', true);
            $pdf->Cell(35, 8, 'Farmer Earnings (KES)', 1, 0, 'C', true);
            $pdf->Cell(35, 8, 'Revenue (KES)', 1, 1, 'C', true);

            $pdf->SetFont('helvetica', '', 9);
            foreach ($sales as $sale) {
                $pdf->Cell(30, 6, $sale['sale_date'], 1, 0, 'L');
                $pdf->Cell(30, 6, number_format($sale['qty'], 2), 1, 0, 'R');
                $pdf->Cell(30, 6, number_format($sale['sale_price_per_liter'], 2), 1, 0, 'R');
                $pdf->Cell(30, 6, number_format($sale['sale_amount'], 2), 1, 0, 'R');
                $pdf->Cell(35, 6, number_format($sale['farmer_earnings'], 2), 1, 0, 'R');
                $pdf->Cell(35, 6, number_format($sale['revenue'], 2), 1, 1, 'R');
            }

            $pdf->Ln(10);
            $pdf->SetFont('helvetica', 'B', 12);
            $pdf->Cell(0, 10, 'Report Summary', 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 10);

            $pdf->Cell(70, 8, 'Total Quantity (L):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_qty, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Total Sales Amount (KES):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_amount, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Total Farmer Earnings (KES):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_farmer_earnings, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Total Revenue (KES):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_revenue, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Generated:', 0, 0, 'L');
            $pdf->Cell(0, 8, date('Y-m-d H:i:s'), 0, 1, 'L');
        } else {
            // FPDF
            $pdf = new FPDF('P', 'mm', 'A4');
            $pdf->AddPage();

            $pdf->SetFont('Arial', 'B', 16);
            $pdf->Cell(0, 10, 'Sales Report', 0, 1, 'C');
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->Cell(0, 10, date('F j, Y', strtotime($start_date)) . ' to ' . date('F j, Y', strtotime($end_date)), 0, 1, 'C');
            $pdf->Ln(5);

            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetFillColor(200, 220, 255);
            // Columns: Date, Quantity, Price/L, Total Sale, Farmer Earnings, Revenue
            $pdf->Cell(30, 8, 'Date', 1, 0, 'C', true);
            $pdf->Cell(30, 8, 'Quantity (L)', 1, 0, 'C', true);
            $pdf->Cell(30, 8, 'Price/L (KES)', 1, 0, 'C', true);
            $pdf->Cell(30, 8, 'Total Sale (KES)', 1, 0, 'C', true);
            $pdf->Cell(35, 8, 'Farmer Earnings (KES)', 1, 0, 'C', true);
            $pdf->Cell(35, 8, 'Revenue (KES)', 1, 1, 'C', true);

            $pdf->SetFont('Arial', '', 9);
            foreach ($sales as $sale) {
                $pdf->Cell(30, 6, $sale['sale_date'], 1, 0, 'L');
                $pdf->Cell(30, 6, number_format($sale['qty'], 2), 1, 0, 'R');
                $pdf->Cell(30, 6, number_format($sale['sale_price_per_liter'], 2), 1, 0, 'R');
                $pdf->Cell(30, 6, number_format($sale['sale_amount'], 2), 1, 0, 'R');
                $pdf->Cell(35, 6, number_format($sale['farmer_earnings'], 2), 1, 0, 'R');
                $pdf->Cell(35, 6, number_format($sale['revenue'], 2), 1, 1, 'R');
            }

            $pdf->Ln(10);
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->Cell(0, 10, 'Report Summary', 0, 1, 'L');
            $pdf->SetFont('Arial', '', 10);

            $pdf->Cell(70, 8, 'Total Quantity (L):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_qty, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Total Sales Amount (KES):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_amount, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Total Farmer Earnings (KES):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_farmer_earnings, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Total Revenue (KES):', 0, 0, 'L');
            $pdf->Cell(0, 8, number_format($total_revenue, 2), 0, 1, 'L');
            $pdf->Cell(70, 8, 'Generated:', 0, 0, 'L');
            $pdf->Cell(0, 8, date('Y-m-d H:i:s'), 0, 1, 'L');
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="sales_report_' . $start_date . '_to_' . $end_date . '.pdf"');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        $pdf->Output('D', 'sales_report_' . $start_date . '_to_' . $end_date . '.pdf');
    } catch (Exception $e) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        error_log("PDF Generation Error: " . $e->getMessage());
        $_SESSION['message'] = "PDF generation failed. Using CSV format instead.";
        $_SESSION['message_type'] = "error";
        generateSalesCSVReport($start_date, $end_date, $conn);
    }
    exit();
}