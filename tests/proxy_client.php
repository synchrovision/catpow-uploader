<?php
// The Python runner provides an isolated copy of the bootstrap and a temporary workspace.
require $argv[1];
$_ENV=json_decode($argv[2],true,512,JSON_THROW_ON_ERROR);
function check($value,$message){if(!$value){throw new RuntimeException($message);}}
switch($argv[3]){
	case 'ftp':
		upload_files_with_ftp(['nested/file #%.bin','nested/deeper/text.txt']);
		unlink(ABSPATH.'/nested/file #%.bin');
		unlink(ABSPATH.'/nested/deeper/text.txt');
		download_files_with_ftp(['nested']);
		check(file_get_contents(ABSPATH.'/nested/file #%.bin')==="\0binary\xff",'Binary round trip failed');
		check(file_get_contents(ABSPATH.'/nested/deeper/text.txt')==="hello\r\n",'Text round trip failed');
		unset($_ENV['SFTP_HOST']);
		upload_files(['- nested/file #%.bin','- nested/']);
		break;
	case 'ftp_direct_delete':
		unset($_ENV['SFTP_HOST']);
		upload_files(['- nested/']);
		break;
	case 'tunnel':
		$socket=uploader_http_tunnel(uploader_proxy_config('SFTP'),'ssh.invalid',22);
		check(fgets($socket)==="SSH-2.0-test\r\n",'SSH banner was consumed');
		fclose($socket);
		break;
	case 'sftp':
		$sftp=uploader_sftp_connection();
		$property=new ReflectionProperty(phpseclib3\Net\SSH2::class,'fsock');
		$property->setAccessible(true);
		$socket=$property->getValue($sftp);
		check(is_resource($socket) && fgets($socket)==="SSH-2.0-test\r\n",'phpseclib did not receive tunnel');
		break;
	case 'failed_download':
		$ftp=new UploaderProxyFTP(true);
		$local=ABSPATH.'/preserved.bin';
		file_put_contents($local,'original');
		try{$ftp->download('missing.bin',$local);}
		catch(RuntimeException $e){
			check(file_get_contents($local)==='original','Failed download overwrote local file');
			check(glob(ABSPATH.'/.uploader-*')===[],'Temporary file leaked');
			break;
		}
		throw new RuntimeException('Missing file download succeeded');
	case 'active':
		$_ENV['FTP_PASSIVE']='no';
		try{new UploaderProxyFTP();}
		catch(InvalidArgumentException $e){break;}
		throw new RuntimeException('Active mode was accepted');
	case 'reject':
		try{uploader_http_tunnel(uploader_proxy_config('SFTP'),'ssh.invalid',22);}
		catch(RuntimeException $e){check(strpos($e->getMessage(),'407')!==false,'Wrong rejection');break;}
		throw new RuntimeException('Rejected proxy accepted');
	case 'bad_response':
		foreach(['malformed.invalid','closed.invalid','timeout.invalid'] as $host){
			try{uploader_http_tunnel(uploader_proxy_config('SFTP'),$host,22);}
			catch(RuntimeException $e){continue;}
			throw new RuntimeException('Invalid proxy response accepted');
		}
		break;
	case 'ftp_reject':
		try{upload_files_with_ftp(['nested/deeper/text.txt']);}
		catch(RuntimeException $e){break;}
		throw new RuntimeException('Rejected FTP proxy accepted');
	case 'invalid':
		foreach(['socks5://localhost:1080','http://user:secret@localhost','http://localhost/path','http://localhost:0'] as $url){
			$_ENV['FTP_PROXY']=$url;
			try{uploader_proxy_config('FTP');}
			catch(InvalidArgumentException $e){continue;}
			throw new RuntimeException('Invalid proxy accepted');
		}
		$_ENV['FTP_PROXY']='';
		check(uploader_proxy_config('FTP')===null,'Empty proxy is not direct mode');
		unset($_ENV['SFTP_PROXY']);
		$sftp=uploader_sftp_connection();
		check($sftp instanceof phpseclib3\Net\SFTP,'Direct SFTP failed');
		break;
}
echo "PASS {$argv[3]}\n";
