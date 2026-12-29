from lab import Lab, sql, here, docker
import subprocess,json

lab=Lab()
try:
    lab.prepare()
    data=sql(lab.tenant,(here/'boundaries.sql').read_text())
    row=json.loads(data)
    if (row['rate'],row['date'],row['code'],row['numbers_null'],row['repeated'],row['extra_scale']) != (
        '0.00000001','2024-02-29','00000001',2,2,'0.123456789124'):
        raise ValueError(row)
    command=r"""
    require 'vendor/autoload.php';
    $row=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $q=App\Support\Exact\Decimal::readRequired($row,'total');
    if ((string)$q!=='1/3' || (string)$q->multipliedBy(3)->simplified()!=='1'
        || App\Support\Exact\Decimal::represent($q,12,true)!==$row['total']) exit(2);
    echo "1/3 + 1/3 + 1/3 = 1\n";
    """
    subprocess.run(docker+['exec','-i','-u','www-data','sab19-dev-php-1','php','-r',command],
                   input=data,text=True,check=True)
    print(data)
finally:
    lab.close()
