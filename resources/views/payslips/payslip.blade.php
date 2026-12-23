@php
    use App\Support\PayslipDataBuilder;

    $money = fn (?string $amount) => $amount === null ? '' : PayslipDataBuilder::formatDisplayAmount($amount);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payslip</title>
    <style>
        @page { margin: 36px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #222; }
        h1 { font-size: 16px; margin: 0; text-align: center; }
        h2 { font-size: 12px; margin: 14px 0 4px; border-bottom: 1px solid #888; padding-bottom: 2px; }
        .subtitle { text-align: center; margin: 2px 0 12px; font-size: 13px; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 3px 4px; vertical-align: top; }
        th { text-align: left; background: #eee; }
        .amount { text-align: right; white-space: nowrap; }
        .label { width: 28%; color: #555; }
        .note { color: #555; font-size: 10px; }
        .total td { border-top: 1px solid #888; font-weight: bold; }
        .net td { border-top: 2px solid #222; font-weight: bold; font-size: 13px; }
        .page { page-break-after: always; }
        .page.last { page-break-after: auto; }
    </style>
</head>
<body>
@foreach ($payslips as $payslip)
    <div class="page {{ $loop->last ? 'last' : '' }}">
        <h1>{{ $payslip['school_name'] }}</h1>
        <div class="subtitle">Payslip</div>

        <table>
            <tr>
                <td class="label">Payroll run</td>
                <td>{{ $payslip['payroll_run']['run_number'] }} ({{ $payslip['payroll_run']['type'] === 'off_cycle' ? 'Off-cycle' : 'Regular' }})</td>
                <td class="label">Pay date</td>
                <td>{{ $payslip['payroll_run']['pay_date'] }}</td>
            </tr>
            @if ($payslip['payroll_run']['period_start'] !== null)
                <tr>
                    <td class="label">Pay period</td>
                    <td colspan="3">{{ $payslip['payroll_run']['period_start'] }} to {{ $payslip['payroll_run']['period_end'] }}</td>
                </tr>
            @endif
        </table>

        <h2>Employee</h2>
        <table>
            <tr>
                <td class="label">Employee no.</td>
                <td>{{ $payslip['employee']['employee_no'] }}</td>
                <td class="label">Name</td>
                <td>{{ $payslip['employee']['name'] }}</td>
            </tr>
            <tr>
                <td class="label">Department</td>
                <td>{{ $payslip['employee']['department'] }}</td>
                <td class="label">Position</td>
                <td>{{ $payslip['employee']['position'] }}</td>
            </tr>
            <tr>
                <td class="label">Pay basis</td>
                <td>{{ $payslip['employee']['pay_basis'] }}</td>
                <td class="label">Rate</td>
                <td>{{ $money($payslip['employee']['rate']) }}</td>
            </tr>
        </table>

        <h2>Earnings</h2>
        <table>
            @foreach ($payslip['earnings'] as $earning)
                <tr>
                    <td>{{ $earning['name'] }}</td>
                    <td class="amount">{{ $money($earning['amount']) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td>Gross pay</td>
                <td class="amount">{{ $money($payslip['gross_pay']) }}</td>
            </tr>
        </table>

        <h2>Deductions</h2>
        <table>
            @foreach ($payslip['deductions'] as $deduction)
                <tr>
                    <td>
                        {{ $deduction['name'] }}
                        @if ($deduction['remaining_balance'] !== null)
                            <span class="note">Balance: {{ $money($deduction['remaining_balance']) }}</span>
                        @endif
                    </td>
                    <td class="amount">{{ $money($deduction['amount']) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td>Total deductions</td>
                <td class="amount">{{ $money($payslip['total_deductions']) }}</td>
            </tr>
        </table>

        <table>
            <tr class="net">
                <td>Net pay</td>
                <td class="amount">{{ $money($payslip['net_pay']) }}</td>
            </tr>
        </table>
        @if ($payslip['deferred'] !== '0.00')
            <p class="note">Deferred to a later pay: {{ $money($payslip['deferred']) }}</p>
        @endif

        <h2>Year to date</h2>
        <table>
            <tr>
                <td class="label">Gross pay</td>
                <td class="amount">{{ $money($payslip['year_to_date']['gross_pay']) }}</td>
                <td class="label">Withholding tax</td>
                <td class="amount">{{ $money($payslip['year_to_date']['withholding_tax']) }}</td>
                <td class="label">Employee shares</td>
                <td class="amount">{{ $money($payslip['year_to_date']['employee_shares']) }}</td>
            </tr>
        </table>

        @if (count($payslip['leave_balances']) > 0)
            <h2>Leave balances</h2>
            <table>
                @foreach ($payslip['leave_balances'] as $leaveBalance)
                    <tr>
                        <td>{{ $leaveBalance['leave_type'] }}</td>
                        <td class="amount">{{ $leaveBalance['available'] }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    </div>
@endforeach
</body>
</html>
