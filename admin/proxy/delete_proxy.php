<?php
require_once __DIR__ . '/../../config/database.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success'=>false,'message'=>'POST required']); exit; }
$id=(int)($_POST['proxy_id']??0);
if($id<=0){echo json_encode(['success'=>false,'message'=>'Invalid proxy id']);exit;}
$st=$conn->prepare("UPDATE proxy_assignments SET status='Cancelled' WHERE proxy_id=?");
$st->bind_param('i',$id);
$ok=$st->execute(); $err=$st->error; $st->close();
echo json_encode(['success'=>$ok,'message'=>$ok?'Proxy cancelled.':$err]);
