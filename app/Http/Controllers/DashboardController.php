<?php

namespace App\Http\Controllers;

use App\Services\ReportService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ReportService $reports)
    {
        return view('dashboard', $reports->dashboard($this->filterDate($request)));
    }
}
