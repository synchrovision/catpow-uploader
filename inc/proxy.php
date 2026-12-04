<?php
/* Explicit proxy settings only: never fall back to a direct connection on failure. */
function uploader_proxy_config($protocol){
	$url=trim($_ENV[$protocol.'_PROXY']??'');
	if($url===''){return null;}
	$parts=parse_url($url);
	if($parts===false || strtolower($parts['scheme']??'')!=='http' || empty($parts['host']) ||
		isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
		!in_array($parts['path']??'',['','/'],true)){
		throw new InvalidArgumentException($protocol.'_PROXY must be http://host:port (credentials use separate settings)');
	}
	$timeout=filter_var($_ENV[$protocol.'_PROXY_TIMEOUT']??30,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
	if($timeout===false){throw new InvalidArgumentException($protocol.'_PROXY_TIMEOUT must be a positive integer');}
	$port=$parts['port']??8080;
	if($port<1 || $port>65535){throw new InvalidArgumentException('Invalid proxy port');}
	$user=$_ENV[$protocol.'_PROXY_USER']??'';
	if(strpos($user,':')!==false){throw new InvalidArgumentException('Proxy username cannot contain a colon');}
	return ['host'=>$parts['host'],'port'=>$port,'timeout'=>$timeout,
		'user'=>$user,'password'=>$_ENV[$protocol.'_PROXY_PASSWORD']??''];
}

function uploader_sftp_connection(){
	$host=$_ENV['SFTP_HOST'];
	$port=(int)($_ENV['SFTP_PORT']??22);
	$proxy=uploader_proxy_config('SFTP');
	if($proxy===null){return new \phpseclib3\Net\SFTP($host,$port);}
	$socket=uploader_http_tunnel($proxy,$host,$port);
	try{return new \phpseclib3\Net\SFTP($socket,$port,$proxy['timeout']);}
	catch(\Throwable $e){fclose($socket);throw $e;}
}

function uploader_http_tunnel($proxy,$host,$port){
	$host=trim($host,'[]');
	if($host==='' || preg_match('/[\s\x00-\x1f\x7f\/]/',$host) || $port<1 || $port>65535){
		throw new InvalidArgumentException('Invalid SFTP host or port');
	}
	$target=(strpos($host,':')!==false?'['.$host.']':$host).':'.$port;
	$socket=@stream_socket_client('tcp://'.$proxy['host'].':'.$proxy['port'],$errno,$error,$proxy['timeout']);
	if($socket===false){throw new RuntimeException('Unable to connect to SFTP proxy');}
	try{
		stream_set_timeout($socket,$proxy['timeout']);
		$request="CONNECT {$target} HTTP/1.1\r\nHost: {$target}\r\n";
		if($proxy['user']!=='' || $proxy['password']!==''){
			$request.='Proxy-Authorization: Basic '.base64_encode($proxy['user'].':'.$proxy['password'])."\r\n";
		}
		$request.="\r\n";
		while($request!==''){
			$written=fwrite($socket,$request);
			if(!$written){throw new RuntimeException('Failed to write SFTP proxy request');}
			$request=substr($request,$written);
		}
		// Read exactly the headers, leaving any SSH banner buffered for phpseclib.
		$headers='';
		$deadline=microtime(true)+$proxy['timeout'];
		while(substr($headers,-4)!=="\r\n\r\n"){
			$remaining=$deadline-microtime(true);
			if($remaining<=0){throw new RuntimeException('SFTP proxy response timed out');}
			stream_set_timeout($socket,(int)$remaining,(int)(($remaining-(int)$remaining)*1000000));
			$byte=fread($socket,1);
			if($byte===false || $byte===''){throw new RuntimeException('Incomplete or timed out SFTP proxy response');}
			$headers.=$byte;
			if(strlen($headers)>65536){throw new RuntimeException('SFTP proxy response headers too large');}
		}
		if(!preg_match('/^HTTP\/1\.[01] (\d{3})(?:\s|\r)/',$headers,$match)){
			throw new RuntimeException('Invalid SFTP proxy response');
		}
		if((int)$match[1]<200 || (int)$match[1]>=300){
			throw new RuntimeException('SFTP proxy CONNECT failed (HTTP '.$match[1].')');
		}
		stream_set_timeout($socket,$proxy['timeout']);
		return $socket;
	}
	catch(\Throwable $e){fclose($socket);throw $e;}
}

class UploaderProxyFTP{
	private const CURL_QUOTE_ERROR=21; // libcurl CURLE_QUOTE_ERROR
	private $proxy;
	private $ssl;
	public function __construct($download=false){
		$this->proxy=uploader_proxy_config('FTP');
		if($this->proxy===null){throw new InvalidArgumentException('FTP_PROXY is required');}
		if(!extension_loaded('curl')){throw new RuntimeException('FTP proxy connections require the PHP curl extension');}
		if(in_array(strtolower((string)($_ENV['FTP_PASSIVE']??'')),['no','0','off','false'],true)){
			throw new InvalidArgumentException('FTP proxy connections require passive mode');
		}
		// Preserve the existing upload/download TLS defaults.
		$this->ssl=isset($_ENV['FTP_SSL'])?!in_array(strtolower($_ENV['FTP_SSL']),['off','0'],true):!$download;
	}
	private function path($file){
		$root=$_ENV['FTP_ROOT_PATH']??'';
		if($root!=='' && trim($root,'/')===''){return '/'.$file;}
		$root=rtrim($root,'/');
		return ($root===''?'':$root.'/').$file;
	}
	private function request($file,$options=[]){
		$host=$_ENV['FTP_HOST'];
		if(strpos($host,':')!==false && $host[0]!=='['){$host='['.$host.']';}
		$path=implode('/',array_map('rawurlencode',explode('/',$this->path($file))));
		$con=curl_init();
		try{
			curl_setopt_array($con,$options+[
				CURLOPT_URL=>'ftp://'.$host.':'.(int)($_ENV['FTP_PORT']??21).'/'.$path,
				CURLOPT_USERNAME=>$_ENV['FTP_USER'],CURLOPT_PASSWORD=>$_ENV['FTP_PASSWORD'],
				CURLOPT_PROXY=>'http://'.$this->proxy['host'].':'.$this->proxy['port'],
				CURLOPT_PROXYTYPE=>CURLPROXY_HTTP,CURLOPT_HTTPPROXYTUNNEL=>true,
				CURLOPT_NOPROXY=>'',CURLOPT_PROXYAUTH=>CURLAUTH_BASIC,
				CURLOPT_PROXYUSERNAME=>$this->proxy['user'],CURLOPT_PROXYPASSWORD=>$this->proxy['password'],
				CURLOPT_CONNECTTIMEOUT=>$this->proxy['timeout'],
				CURLOPT_LOW_SPEED_LIMIT=>1,CURLOPT_LOW_SPEED_TIME=>$this->proxy['timeout'],
				CURLOPT_FTP_SKIP_PASV_IP=>true,CURLOPT_USE_SSL=>$this->ssl?CURLUSESSL_ALL:CURLUSESSL_NONE,
				CURLOPT_RETURNTRANSFER=>true
			]);
			$result=curl_exec($con);
			if($result===false){
				// Do not include server/proxy responses, which may contain credentials.
				$error=curl_errno($con);
				throw new RuntimeException('FTP proxy operation failed (cURL '.$error.')',$error);
			}
			return $result;
		}
		finally{curl_close($con);}
	}
	public function upload($file,$local){
		$fp=@fopen($local,'rb');
		if(!$fp){throw new RuntimeException('Local upload file could not be opened');}
		try{
			$this->request($file,[CURLOPT_UPLOAD=>true,CURLOPT_INFILE=>$fp,CURLOPT_INFILESIZE=>filesize($local),
				CURLOPT_FTP_CREATE_MISSING_DIRS=>CURLFTP_CREATE_DIR_RETRY,CURLOPT_TRANSFERTEXT=>is_ascii_maybe($file)]);
		}
		finally{fclose($fp);}
	}
	private function deleteEntry($command,$file){
		// CWD is performed by cURL before PREQUOTE, so relative roots work too.
		$this->request(dirname($file).'/',[CURLOPT_NOBODY=>true,CURLOPT_PREQUOTE=>[$command.' '.basename($file)]]);
	}
	public function delete($file){
		$file=rtrim($file,'/');
		if(!uploader_can_delete_path($file)){throw new InvalidArgumentException('Invalid FTP delete path');}
		try{$this->deleteEntry('DELE',$file);}
		catch(RuntimeException $e){
			if($e->getCode()!==self::CURL_QUOTE_ERROR){throw $e;}
			$this->deleteDirectory($file);
		}
	}
	private function deleteDirectory($dir){
		try{$this->deleteEntry('RMD',$dir);return;}
		catch(RuntimeException $e){if($e->getCode()!==self::CURL_QUOTE_ERROR){throw $e;}}
		foreach($this->directoryEntries($dir) as [$path,$type]){
			if(!uploader_can_delete_path($path)){throw new RuntimeException('Invalid FTP delete path');}
			if($type==='dir'){$this->deleteDirectory($path);}
			else{$this->deleteEntry('DELE',$path);}
		}
		$this->deleteEntry('RMD',$dir);
	}
	public function download($file,$local){
		$dir=dirname($local);
		if(!is_dir($dir) && !mkdir($dir,0755,true)){throw new RuntimeException('Cannot create download directory');}
		$temp=tempnam($dir,'.uploader-');
		if($temp===false){throw new RuntimeException('Cannot create temporary download');}
		$fp=fopen($temp,'wb');
		try{
			if($fp===false){throw new RuntimeException('Cannot open temporary download');}
			$this->request($file,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FILE=>$fp,CURLOPT_TRANSFERTEXT=>is_ascii_maybe($file)]);
			fclose($fp);$fp=null;
			$mode=file_exists($local)?(fileperms($local)&0777):(0666&~umask());
			if(!chmod($temp,$mode)){throw new RuntimeException('Cannot set download permissions');}
			if(!rename($temp,$local)){throw new RuntimeException('Cannot save download');}
		}
		finally{if(is_resource($fp)){fclose($fp);}if(file_exists($temp)){unlink($temp);}}
	}
	public function files($file){
		try{$this->request($file,[CURLOPT_NOBODY=>true]);return [$file];}
		catch(RuntimeException $e){}
		$files=[];
		foreach($this->directoryEntries($file) as [$path,$type]){
			if(in_array(basename($path),['.DS_Store','_notes','.git'],true)){continue;}
			if($type==='dir'){$files=array_merge($files,$this->files($path));}
			elseif($type==='file'){$files[]=$path;}
		}
		return $files;
	}
	private function directoryEntries($dir){
		$dir=rtrim($dir,'/').'/';
		$list=$this->request($dir,[CURLOPT_CUSTOMREQUEST=>'MLSD']);
		foreach(explode("\n",$list) as $line){
			if(trim($line)===''){continue;}
			if(!preg_match('/^(.+?;) (.*)$/',rtrim($line,"\r"),$match)){
				throw new RuntimeException('Invalid FTP MLSD response');
			}
			$name=$match[2];
			preg_match('/(?:^|;)type=([^;]+);/i',$match[1],$type);
			$type=strtolower($type[1]??'');
			if($name==='.' || $name==='..' || in_array($type,['cdir','pdir'],true)){continue;}
			if($name==='' || strpbrk($name,"/\\\0")!==false){throw new RuntimeException('Invalid FTP listing name');}
			yield [$dir.$name,$type];
		}
	}
}

function transfer_files_with_ftp_proxy($files,$download=false){
	$ftp=new UploaderProxyFTP($download);
	echo "ftp proxy connection start\n";
	foreach($files as $file){
		if($download){
			foreach($ftp->files($file) as $remote){
				$ftp->download($remote,ABSPATH.'/'.$remote);
				echo "download {$remote}\n";
			}
		}
		elseif(substr($file,0,2)==='- '){$ftp->delete(substr($file,2));echo 'delete '.substr($file,2)."\n";}
		else{$ftp->upload($file,ABSPATH.'/'.$file);echo "upload {$file}\n";}
	}
	echo "ftp proxy connection end\n";
}
