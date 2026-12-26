<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Assets Export - {{ $propertyName }}</title>
    <style>
        @page { margin: 12px 14px 28px 14px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 8px; margin: 0; padding: 0; color: #333; }
        .header { margin-bottom: 10px; border-bottom: 2px solid #ccc; padding-bottom: 6px; }
        .title { font-size: 14px; font-weight: bold; margin: 0 0 4px 0; }
        .info { font-size: 10px; margin: 0 0 3px 0; }
        .filters { font-size: 9px; color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; table-layout: fixed; }
        th, td { border: 1px solid #ddd; padding: 3px 4px; text-align: left; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; }
        th { background-color: #f8f9fa; font-weight: bold; color: #333; }
        tr:nth-child(even) { background-color: #fdfdfd; }
        .eol-overdue { background-color: #fee2e2; color: #991b1b; font-weight: bold; }
        .footer { position: fixed; bottom: -18px; left: 0px; right: 0px; height: 20px; font-size: 8px; color: #888; text-align: center; }
        .page-number:after { content: counter(page); }
    </style>
</head>
<body>
    <div class="footer">
        Generated on {{ date('Y-m-d H:i') }} | Page <span class="page-number"></span>
    </div>

    <div class="header">
        <h1 class="title">Assets Export</h1>
        <p class="info">Property: {{ $propertyName }}</p>
        <div class="filters">
            @if(!empty($filters))
                <strong>Filters Applied:</strong>
                @foreach($filters as $key => $value)
                    {{ ucfirst($key) }}: {{ $value }}@if(!$loop->last) | @endif
                @endforeach
            @else
                <strong>Filters Applied:</strong> None
            @endif
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width: 3%;">No.</th>
                <th style="width: 7%;">Tag</th>
                <th style="width: 11%;">Name</th>
                <th style="width: 7%;">Category</th>
                <th style="width: 7%;">Department</th>
                <th style="width: 7%;">Location</th>
                <th style="width: 7%;">Service<br>Type</th>
                <th style="width: 6%;">Status</th>
                <th style="width: 7%;">Serial<br>Number</th>
                <th style="width: 6%;">Model</th>
                <th style="width: 6%;">Purchase<br>Date</th>
                <th style="width: 6%;">Warranty<br>Date</th>
                <th style="width: 6%;">EOL<br>Date</th>
                <th style="width: 6%;">Vendor</th>
                <th style="width: 8%;">Remarks</th>
            </tr>
        </thead>
        <tbody>
            @foreach($assets as $index => $asset)
            @php
                $isEolOverdue = $asset->eol_date && $asset->eol_date->lt(today());
            @endphp
            <tr>
                <td>{{ $index + 1 }}</td>
                <td>{{ $asset->tag }}</td>
                <td>{{ $asset->name }}</td>
                <td>{{ $asset->category?->name ?? 'N/A' }}</td>
                <td>{{ $asset->department?->name ?? 'N/A' }}</td>
                <td>{{ $asset->location ?: '-' }}</td>
                <td>{{ $asset->service_type ?: '-' }}</td>
                <td>{{ str_replace('_', ' ', ucfirst($asset->status)) }}</td>
                <td>{{ $asset->serial_number }}</td>
                <td>{{ $asset->model }}</td>
                <td>{{ $asset->purchase_date ? $asset->purchase_date->format('Y-m-d') : 'N/A' }}</td>
                <td>{{ $asset->warranty_date ? $asset->warranty_date->format('Y-m-d') : 'N/A' }}</td>
                <td @if($isEolOverdue) class="eol-overdue" @endif>{{ $asset->eol_date ? $asset->eol_date->format('Y-m-d') : 'N/A' }}</td>
                <td>{{ $asset->vendor }}</td>
                <td>{{ $asset->remarks }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
