<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Illuminate\Support\Collection;

class GenericCollectionExport implements FromCollection, WithHeadings
{
    protected $data;

    public function __construct(Collection $data)
    {
        $this->data = $data;
    }

    /**
    * @return \Illuminate\Support\Collection
    */
    public function collection()
    {
        return $this->data;
    }

    /**
    * @return array
    */
    public function headings(): array
    {
        // Dynamically get headers from the first row of our filtered data
        if ($this->data->isEmpty()) {
            return [];
        }

        return array_keys($this->data->first());
    }
}