<?php

namespace App\Http\Controllers\Master;

class MapelController extends MasterController
{
    protected const LAYANAN    = 'mapel';
    protected const SUMBER     = 'mapel';
    protected const ID         = 'idPelajaran';
    protected const CATAT_BUAT = ['namaPelajaran', 'kode'];
    protected const CATAT_UBAH = ['namaPelajaran', 'kode'];
}
