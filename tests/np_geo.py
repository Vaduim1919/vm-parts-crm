# Довідник міст і відділень для підставної Нової Пошти: формат відповідей як у справжньої.
C={'чернівці':[('м. Чернівці, Чернівецька обл.','cv')],'борщів':[('с. Борщів, Бориспільський р-н, Київська обл.','bk'),('м. Борщів, Чортківський р-н, Тернопільська обл.','bt')],
'миколаїв':[('м. Миколаїв, Стрийський р-н, Львівська обл.','ml'),('м. Миколаїв, Миколаївська обл.','mm')],'іванівка':[('с. Іванівка, Білоцерківський р-н, Київська обл.','i1'),('с. Іванівка, Уманський р-н, Черкаська обл.','i2')],
'лозова':[('м. Лозова, Лозівський р-н, Харківська обл.','lz'),('с. Черкаська Лозова, Дергачівський р-н, Харківська обл.','lc')],'вінниця':[('м. Вінниця, Вінницька обл.','city-vn')],'харків':[('м. Харків, Харківська обл.','city-kh')],'дніпро':[('м. Дніпро, Дніпропетровська обл.','dn')]}
def cities(q):
    q=q.lower()
    return [{'Present':p,'DeliveryCity':r,'MainDescription':p.split(',')[0].split('. ',1)[1]} for k,L in C.items() if k.startswith(q) for p,r in L]
def whs(p):
    if p.get('Ref'): return [{'Ref':p['Ref'],'CityRef':'lz','CityDescription':'Лозова (Харківська обл.)','SettlementTypeDescription':'місто','SettlementAreaDescription':'Харківська','Description':'Відділення №2 (до 30 кг): вул. 1-й мікрорайон, 17/4','Number':'2','CategoryOfWarehouse':'Branch'}] if p['Ref'].startswith('aaaa') else []
    n=str(p.get('WarehouseId') or p.get('FindByString') or '1')
    if n=='999': return []
    return [{'Ref':f"{p['CityRef']}-p{n}",'Description':f'Поштомат "Нова Пошта" №{n}: вул. Б, 2','Number':n,'CategoryOfWarehouse':'Postomat'},{'Ref':f"{p['CityRef']}-{n}",'Description':f'Відділення №{n}: вул. А, 1','Number':n,'CategoryOfWarehouse':'Branch'},{'Ref':'zz','Description':f'Відділення №1{n}','Number':'1'+n,'CategoryOfWarehouse':'Branch'}]
