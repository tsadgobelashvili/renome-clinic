<?php
namespace App\Models;
class ClinicalUserAccess extends \Illuminate\Database\Eloquent\Model
{
 protected $table='clinical_user_access';protected $guarded=[];
 protected function casts(): array{return ['enabled'=>'boolean','session_version'=>'integer'];}
}
