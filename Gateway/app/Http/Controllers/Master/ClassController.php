<?php

namespace App\Http\Controllers\Master;

class ClassController extends MasterController
{
    protected const LAYANAN    = 'class';
    protected const SUMBER     = 'kelas';
    protected const ID         = 'idKelas';
    protected const SARING     = ['page', 'per_page', 'search', 'tingkat', 'jurusan'];
    protected const CATAT_BUAT = ['namaKelas', 'tingkat', 'jurusan'];
    protected const CATAT_UBAH = ['namaKelas', 'tingkat', 'jurusan'];
}
